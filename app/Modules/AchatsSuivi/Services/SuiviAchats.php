<?php

namespace App\Modules\AchatsSuivi\Services;

use App\Commun\Dates;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Quantites;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Support\Facades\DB;

/**
 * Lien entre le magasin et les achats, vu du magasin :
 *  - ce qui est en commande pour un article (bons validés pas encore reçus) et les demandes d'achat en cours ;
 *  - la proposition de demande d'achat d'après les seuils (sans recommander ce qui est déjà demandé ou commandé).
 * Aucun prix n'est renvoyé par « enCommande » : c'est l'information du magasinier.
 */
class SuiviAchats
{
    private const SQL_RECU = "coalesce((select sum(r.quantite) from achats.receptions r
                                join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE'
                               where r.ligne_id = l.id), 0)";

    /**
     * @param  string[]  $articleIds
     * @return array{commandes: array, demandes: array}
     */
    public function enCommande(Connecte $c, array $articleIds, ?string $siteId): array
    {
        $articleIds = array_values(array_unique(array_map('strtolower', $articleIds)));
        if ($articleIds === []) {
            return ['commandes' => [], 'demandes' => []];
        }
        $aujourdhui = Dates::aujourdhui()->toDateString();

        $q = DB::table('achats.lignes as l')
            ->join('achats.commandes as c', 'c.id', '=', 'l.commande_id')
            ->join('achats.fournisseurs as f', 'f.id', '=', 'c.fournisseur_id')
            ->join('socle.sites as s', 's.id', '=', 'c.site_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('c.statut', 'VALIDEE')->whereIn('l.article_id', $articleIds)
            ->whereRaw('l.quantite > '.self::SQL_RECU);
        $c->droits()->filtrerSites($q, 'stock.consulter', 'c.site_id');
        if ($siteId) {
            $q->where('c.site_id', strtolower($siteId));
        }
        $commandes = $q->orderByRaw('c.date_livraison_prevue nulls last')->orderBy('c.numero')
            ->get(['c.id as commande_id', 'c.numero', 'c.numero_achats', 'c.site_id', 's.code as site', 'f.nom as fournisseur',
                'c.date_commande', 'c.date_livraison_prevue', 'l.article_id', 'a.reference', 'u.code as unite', 'l.quantite',
                DB::raw(self::SQL_RECU.' as recu')])
            ->map(function ($l) use ($aujourdhui) {
                $prevue = $l->date_livraison_prevue ? substr($l->date_livraison_prevue, 0, 10) : null;
                $q = Quantites::milliemes($l->quantite);
                $r = Quantites::milliemes($l->recu);

                return ['commande_id' => $l->commande_id, 'numero' => $l->numero, 'numero_achats' => $l->numero_achats,
                    'site_id' => $l->site_id, 'site' => $l->site, 'fournisseur' => $l->fournisseur,
                    'date_commande' => substr($l->date_commande, 0, 10), 'date_livraison_prevue' => $prevue,
                    'en_retard' => $prevue !== null && $prevue < $aujourdhui,
                    'article_id' => $l->article_id, 'reference' => $l->reference, 'unite' => $l->unite,
                    'quantite' => $q / 1000, 'recu' => $r / 1000, 'reste' => max(0, $q - $r) / 1000];
            })->all();

        $q = DB::table('achats.demandes_achat_lignes as l')
            ->join('achats.demandes_achat as d', 'd.id', '=', 'l.demande_achat_id')
            ->join('socle.sites as s', 's.id', '=', 'd.site_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->whereIn('d.statut', ['SOUMISE', 'APPROUVEE'])->whereIn('l.article_id', $articleIds);
        $c->droits()->filtrerSites($q, 'stock.consulter', 'd.site_id');
        if ($siteId) {
            $q->where('d.site_id', strtolower($siteId));
        }
        $demandes = $q->orderBy('d.date_demande')->orderBy('d.numero')
            ->get(['d.id as demande_achat_id', 'd.numero', 'd.statut', 'd.site_id', 's.code as site', 'd.date_demande', 'd.traitee_le',
                'l.article_id', 'a.reference', 'u.code as unite', 'l.quantite'])
            ->map(fn ($l) => ['demande_achat_id' => $l->demande_achat_id, 'numero' => $l->numero, 'statut' => $l->statut,
                'libelle_statut' => $l->statut === 'SOUMISE' ? 'À approuver' : 'Approuvée, pas encore commandée',
                'site_id' => $l->site_id, 'site' => $l->site, 'date_demande' => substr($l->date_demande, 0, 10),
                'article_id' => $l->article_id, 'reference' => $l->reference, 'unite' => $l->unite,
                'quantite' => Quantites::milliemes($l->quantite) / 1000])->all();

        return ['commandes' => $commandes, 'demandes' => $demandes];
    }

    /**
     * Articles sous le minimum sur un site, avec la quantité à demander pour revenir au maximum.
     * Ce qui est déjà commandé est compté par les seuils ; on retire en plus ce qui est déjà dans une demande d'achat en cours.
     */
    public function propositionDemande(Connecte $c, string $siteId): array
    {
        $siteId = strtolower($siteId);
        $c->droits()->exigerSite('achats.da.saisir', $siteId);
        $lignes = array_values(array_filter(Seuils::etat($siteId), fn ($l) => $l['a_commander'] && $l['quantite_suggeree'] > 0));
        if ($lignes === []) {
            return [];
        }
        $ids = array_column($lignes, 'article_id');
        $dejaDemande = DB::table('achats.demandes_achat_lignes as l')
            ->join('achats.demandes_achat as d', 'd.id', '=', 'l.demande_achat_id')
            ->where('d.site_id', $siteId)->whereIn('d.statut', ['SOUMISE', 'APPROUVEE'])->whereIn('l.article_id', $ids)
            ->groupBy('l.article_id')->selectRaw('l.article_id, sum(l.quantite) as q, string_agg(distinct d.numero, \', \') as numeros')
            ->get()->keyBy('article_id');
        $principaux = DB::table('achats.articles_fournisseurs as af')->join('achats.fournisseurs as f', 'f.id', '=', 'af.fournisseur_id')
            ->whereIn('af.article_id', $ids)->where('af.principal', true)
            ->get(['af.article_id', 'f.id', 'f.nom', 'af.dernier_prix', 'af.devise'])->keyBy('article_id');

        $resultat = [];
        foreach ($lignes as $l) {
            $deja = isset($dejaDemande[$l['article_id']]) ? Quantites::milliemes($dejaDemande[$l['article_id']]->q) : 0;
            $reste = (int) round($l['quantite_suggeree'] * 1000) - $deja;
            if ($reste <= 0) {
                continue;
            }
            $p = $principaux[$l['article_id']] ?? null;
            $resultat[] = [
                'article_id' => $l['article_id'], 'reference' => $l['reference'], 'designation' => $l['designation'], 'unite' => $l['unite'],
                'quantite' => $reste / 1000, 'quantite_seuils' => $l['quantite_suggeree'],
                'deja_demande' => $deja / 1000, 'demandes' => $dejaDemande[$l['article_id']]->numeros ?? null,
                'rupture' => $l['rupture'],
                'fournisseur_id' => $p?->id, 'fournisseur' => $p?->nom,
                'prix_estime' => $p && $p->dernier_prix !== null && $p->devise === 'XAF' ? (float) $p->dernier_prix : null,
            ];
        }

        return $resultat;
    }
}
