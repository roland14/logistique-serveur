<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;

/**
 * Seuils de réapprovisionnement par site et par article :
 *  - minimum : en dessous (stock libre + ce qui arrive), il faut commander ; c'est le point de commande ;
 *  - maximum : le niveau à recompléter ; la quantité suggérée est maximum - (libre + ce qui arrive).
 * « Libre » = stock hors quarantaine, moins les réservations des demandes approuvées.
 * « Ce qui arrive » = transferts en route vers le site, plus les reliquats des bons de commande (module Achats).
 */
class Seuils
{
    public function __construct(private readonly Journal $journal) {}

    public function definir(Connecte $c, array $d): array
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('stock.seuils.gerer', $siteId);
        Emplacements::siteActif($siteId);
        [$article, $unite] = Mouvements::controlerArticle($d['article_id']);
        $min = (float) $d['minimum'] == 0.0 ? 0 : Quantites::controler($d['minimum'], $unite->decimales, $article->reference, $unite->code);
        $max = Quantites::controler($d['maximum'], $unite->decimales, $article->reference, $unite->code);
        if ($max < $min) {
            throw ErreurMetier::regle('SEUILS_INCOHERENTS', "{$article->reference} : le maximum doit être supérieur ou égal au minimum.");
        }

        return DB::transaction(function () use ($c, $siteId, $article, $min, $max) {
            DB::statement('insert into stock.seuils (site_id, article_id, minimum, maximum) values (?, ?, ?, ?)
                on conflict (site_id, article_id) do update set minimum = excluded.minimum, maximum = excluded.maximum, modifie_le = now()',
                [$siteId, $article->id, Quantites::versBase($min), Quantites::versBase($max)]);
            $this->journal->ecrire($c->id(), 'SEUILS', 'article', $article->id,
                apres: ['site_id' => $siteId, 'minimum' => $min / 1000, 'maximum' => $max / 1000]);

            return self::etat($siteId, [$article->id])[0];
        });
    }

    public function supprimer(Connecte $c, string $siteId, string $articleId): void
    {
        $c->droits()->exigerSite('stock.seuils.gerer', strtolower($siteId));
        DB::transaction(function () use ($c, $siteId, $articleId) {
            DB::table('stock.seuils')->where('site_id', $siteId)->where('article_id', $articleId)->delete();
            $this->journal->ecrire($c->id(), 'SEUILS_RETIRES', 'article', $articleId, apres: ['site_id' => $siteId]);
        });
    }

    /** Seuils d'un site avec la situation de chaque article. ?sous_minimum=1 : seulement ceux à réapprovisionner. */
    public function lister(Connecte $c, string $siteId, bool $sousMinimum): array
    {
        $siteId = strtolower($siteId);
        $c->droits()->aSurSite('stock.consulter', $siteId) || throw ErreurMetier::introuvable('Site introuvable.');
        $lignes = self::etat($siteId);

        return $sousMinimum ? array_values(array_filter($lignes, fn ($l) => $l['a_commander'])) : $lignes;
    }

    /**
     * Situation de chaque article qui a des seuils sur ce site.
     *
     * @return array<int, array>
     */
    public static function etat(string $siteId, ?array $articleIds = null): array
    {
        $seuils = DB::table('stock.seuils as s')->join('catalogue.articles as a', 'a.id', '=', 's.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('s.site_id', $siteId)->when($articleIds, fn ($q) => $q->whereIn('s.article_id', $articleIds))
            ->orderBy('a.reference')
            ->get(['s.article_id', 'a.reference', 'a.designation', 'a.type_article', 'u.code as unite', 's.minimum', 's.maximum']);
        // Outillage : ce qui est prêté aux agents reviendra ; il compte comme possédé, sinon un outil sorti ferait racheter.
        $enPret = DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id')
            ->where('p.site_id', $siteId)->where('p.statut', 'EN_COURS')
            ->whereIn('l.article_id', $seuils->where('type_article', 'OUTILLAGE')->pluck('article_id')->all())
            ->groupBy('l.article_id')
            ->selectRaw('l.article_id, sum(l.quantite - l.quantite_rendue - l.quantite_perdue) as q')->pluck('q', 'article_id')
            ->map(fn ($q) => Quantites::milliemes($q));
        $lignes = [];
        foreach ($seuils as $s) {
            $libre = Reservations::utilisable($siteId, $s->article_id) - Reservations::quantite($siteId, $s->article_id);
            $transit = Quantites::milliemes(DB::table('stock.transfert_lignes as l')->join('stock.transferts as t', 't.id', '=', 'l.transfert_id')
                ->where('t.statut', 'EN_TRANSIT')->where('t.site_arrivee_id', $siteId)->where('l.article_id', $s->article_id)
                ->sum('l.quantite_expediee') ?? 0);
            $commande = 0;
            foreach (config('modules.approvisionnements', []) as $classe) {
                $commande += $classe::enCommande($siteId, $s->article_id);
            }
            $min = Quantites::milliemes($s->minimum);
            $max = Quantites::milliemes($s->maximum);
            $pret = $enPret[$s->article_id] ?? 0;
            $projete = $libre + $transit + $commande + $pret;
            $lignes[] = [
                'article_id' => $s->article_id, 'reference' => $s->reference, 'designation' => $s->designation, 'unite' => $s->unite,
                'minimum' => $min / 1000, 'maximum' => $max / 1000, 'libre' => $libre / 1000, 'en_transit' => $transit / 1000,
                'en_commande' => $commande / 1000, 'en_pret' => $pret / 1000, 'projete' => $projete / 1000,
                'outillage' => $s->type_article === 'OUTILLAGE',
                'rupture' => $libre <= 0, 'a_commander' => $projete <= $min, 'quantite_suggeree' => $projete <= $min ? max(0, $max - $projete) / 1000 : 0,
            ];
        }

        return $lignes;
    }
}
