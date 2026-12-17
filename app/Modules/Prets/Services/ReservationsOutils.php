<?php

namespace App\Modules\Prets\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Mouvements;
use App\Modules\Stock\Services\Quantites;
use App\Modules\Stock\Services\Suivi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Réservation d'outils pour une intervention prévue. Un appareil numéroté ne peut pas être réservé deux fois sur des
 * périodes qui se chevauchent ; pour une quantité, on prévient si les réservations dépassent ce que le site possède.
 * Au moment du prêt, les réservations des autres agents sur la période sont contrôlées (voir conflitsPourPret).
 */
class ReservationsOutils
{
    public function __construct(private readonly Journal $journal) {}

    /**
     * $d : site_id, article_id, numero_serie, quantite, demandeur_id, du, au, motif.
     *
     * @return array{reservation: array, avertissements: list<string>}
     */
    public function reserver(Connecte $c, array $d): array
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite(Prets::PERMISSION_GERER, $siteId);
        $site = Emplacements::siteActif($siteId);
        [$article, $unite] = Mouvements::controlerArticle($d['article_id']);
        Prets::controlerOutil($article, 'PRET');
        $agent = DB::table('socle.demandeurs')->where('id', $d['demandeur_id'])->where('actif', true)->first()
            ?? throw ErreurMetier::regle('AGENT_INCONNU', 'Agent introuvable ou désactivé.');
        $du = Dates::jour($d['du']);
        $au = Dates::jour($d['au'] ?? $d['du']);
        $au->lt($du) && throw ErreurMetier::regle('PERIODE', 'La fin de la réservation ne peut pas être avant son début.');
        $au->lt(Dates::aujourdhui()) && throw ErreurMetier::regle('PERIODE', 'Cette période est déjà passée.');
        $motif = Texte::nettoyer($d['motif'] ?? null) ?? throw ErreurMetier::regle('MOTIF', "Indiquez le motif (l'intervention prévue).");

        $serie = null;
        $q = 1000;
        if ($numero = Texte::nettoyer($d['numero_serie'] ?? null)) {
            $serie = DB::table('stock.series')->where('article_id', $article->id)->where('numero', Suivi::numero($numero))->first()
                ?? throw ErreurMetier::regle('SERIE_INCONNUE', "{$article->reference} : numéro de série {$numero} inconnu.");
            in_array($serie->statut, ['PERDU', 'REBUT', 'HORS_STOCK'], true)
                && throw ErreurMetier::regle('SERIE_INDISPONIBLE', "{$article->reference} n° {$serie->numero} n'est plus utilisable ("
                    .mb_strtolower($serie->statut).').');
        } else {
            $article->mode_suivi === 'SERIE' && empty($d['quantite'])
                && throw ErreurMetier::regle('QUANTITE', 'Choisissez un appareil (numéro de série) ou une quantité.');
            $q = Quantites::controler($d['quantite'] ?? 1, $unite->decimales, $article->reference, $unite->code);
        }

        return DB::transaction(function () use ($c, $site, $article, $unite, $agent, $du, $au, $motif, $serie, $q) {
            $avertissements = [];
            if ($serie) {
                DB::table('stock.series')->where('id', $serie->id)->lockForUpdate()->first();
                $autre = self::chevauchement($site->id, $article->id, $du->toDateString(), $au->toDateString())
                    ->where('r.serie_id', $serie->id)->first(['r.agent', 'r.du', 'r.au']);
                $autre && throw ErreurMetier::conflit("{$article->reference} n° {$serie->numero} est déjà réservé pour {$autre->agent} du "
                    .self::date($autre->du).' au '.self::date($autre->au).'.');
                $pret = DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id')
                    ->where('l.serie_id', $serie->id)->where('p.statut', 'EN_COURS')->whereRaw('l.quantite_rendue + l.quantite_perdue < l.quantite')
                    ->first(['p.numero', 'p.agent', 'p.retour_prevu']);
                if ($pret && ($pret->retour_prevu === null || substr($pret->retour_prevu, 0, 10) >= $du->toDateString())) {
                    $avertissements[] = "{$article->reference} n° {$serie->numero} est actuellement chez {$pret->agent} (prêt {$pret->numero}"
                        .($pret->retour_prevu ? ', retour prévu le '.self::date($pret->retour_prevu) : ', affectation durable').').';
                }
            } else {
                $reserve = Quantites::milliemes(self::chevauchement($site->id, $article->id, $du->toDateString(), $au->toDateString())
                    ->sum('r.quantite') ?? 0);
                $possede = self::possede($site->id, $article->id);
                if ($reserve + $q > $possede) {
                    $avertissements[] = "{$article->reference} : ".Quantites::texte($reserve + $q)." {$unite->code} réservé(s) sur la période pour "
                        .Quantites::texte($possede).' possédé(s) par le site (en magasin et chez les agents).';
                }
            }
            $id = (string) Str::uuid();
            $libelleAgent = mb_substr($agent->nom.($agent->matricule ? " ({$agent->matricule})" : ''), 0, 200);
            DB::table('prets.reservations')->insert([
                'id' => $id, 'site_id' => $site->id, 'article_id' => $article->id, 'serie_id' => $serie?->id,
                'quantite' => Quantites::versBase($q), 'demandeur_id' => $agent->id, 'agent' => $libelleAgent,
                'du' => $du->toDateString(), 'au' => $au->toDateString(), 'motif' => $motif, 'cree_par' => $c->id(),
            ]);
            $this->journal->ecrire($c->id(), 'CREATION', 'reservation_outil', $id, apres: ['article' => $article->reference,
                'serie' => $serie?->numero, 'agent' => $libelleAgent, 'du' => $du->toDateString(), 'au' => $au->toDateString()]);

            return ['reservation' => $this->detail($c, $id), 'avertissements' => $avertissements];
        });
    }

    public function annuler(Connecte $c, string $id, string $motif): array
    {
        $r = DB::table('prets.reservations')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Réservation introuvable.');
        $c->droits()->exigerSite(Prets::PERMISSION_GERER, $r->site_id);
        $r->statut === 'ACTIVE' || throw ErreurMetier::regle('RESERVATION_CLOSE', 'Cette réservation n\'est plus active.');
        DB::table('prets.reservations')->where('id', $id)->update(['statut' => 'ANNULEE', 'motif_annulation' => $motif, 'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'ANNULATION', 'reservation_outil', $id, apres: ['motif' => $motif]);

        return $this->detail($c, $id);
    }

    /** ?site_id=&article_id=&demandeur_id=&statut=ACTIVE|HONOREE|ANNULEE (défaut : actives, pas encore terminées) */
    public function liste(Connecte $c, array $f): array
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, Prets::PERMISSION_VOIR, 'r.site_id');
        foreach (['site_id' => 'r.site_id', 'article_id' => 'r.article_id', 'demandeur_id' => 'r.demandeur_id'] as $champ => $colonne) {
            if ($v = $f[$champ] ?? null) {
                $q->where($colonne, $v);
            }
        }
        if (($f['statut'] ?? 'ACTIVE') === 'ACTIVE') {
            $q->where('r.statut', 'ACTIVE')->where('r.au', '>=', Dates::aujourdhui()->toDateString());
        } elseif ($f['statut'] !== 'TOUTES') {
            $q->where('r.statut', $f['statut']);
        }

        return $q->orderBy('r.du')->orderBy('a.reference')->limit(300)->get()->map(fn ($r) => self::versTableau($r))->all();
    }

    public function detail(Connecte $c, string $id): array
    {
        $r = self::requete()->where('r.id', $id)->first() ?? throw ErreurMetier::introuvable('Réservation introuvable.');
        $c->droits()->aSurSite(Prets::PERMISSION_VOIR, $r->site_id) || throw ErreurMetier::introuvable('Réservation introuvable.');

        return self::versTableau($r);
    }

    /** Le prêt fait pour l'agent qui avait réservé : ses réservations sur ce matériel et cette période sont honorées. */
    public static function honorer(string $pretId, string $siteId, string $demandeurId, array $articleIds, string $du, ?string $au): void
    {
        DB::table('prets.reservations')->where('site_id', $siteId)->where('demandeur_id', $demandeurId)->where('statut', 'ACTIVE')
            ->whereIn('article_id', $articleIds)->where('du', '<=', $au ?? '9999-12-31')->where('au', '>=', $du)
            ->update(['statut' => 'HONOREE', 'pret_id' => $pretId, 'modifie_le' => now()]);
    }

    /**
     * Réservations d'autres agents gênées par ce prêt (même appareil ; ou quantité qui ne suffirait plus).
     *
     * @param  list<array{article_id: string, reference: string, q: int, series: list<string>}>  $lignes
     * @return list<string>
     */
    public static function conflitsPourPret(string $siteId, string $demandeurId, array $lignes, string $du, ?string $au): array
    {
        $fin = $au ?? '9999-12-31';
        $messages = [];
        foreach ($lignes as $l) {
            $autres = self::chevauchement($siteId, $l['article_id'], $du, $fin)->where('r.demandeur_id', '<>', $demandeurId);
            if ($l['series'] !== []) {
                foreach ((clone $autres)->join('stock.series as s', 's.id', '=', 'r.serie_id')->whereIn('s.numero', $l['series'])
                    ->get(['s.numero', 'r.agent', 'r.du', 'r.au']) as $r) {
                    $messages[] = "{$l['reference']} n° {$r->numero} est réservé pour {$r->agent} du ".self::date($r->du).' au '.self::date($r->au).'.';
                }
            } else {
                $reserve = Quantites::milliemes((clone $autres)->whereNull('r.serie_id')->sum('r.quantite') ?? 0);
                if ($reserve > 0) {
                    $libre = (int) Quantites::milliemes(DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
                        ->where('s.site_id', $siteId)->where('s.article_id', $l['article_id'])->where('e.type_emplacement', '<>', 'QUARANTAINE')
                        ->sum('s.quantite') ?? 0);
                    if ($libre - $l['q'] < $reserve) {
                        $messages[] = "{$l['reference']} : ".Quantites::texte($reserve).' réservé(s) par d\'autres agents sur la période ; il n\'en '
                            .'restera que '.Quantites::texte(max(0, $libre - $l['q'])).' en magasin après ce prêt.';
                    }
                }
            }
        }

        return $messages;
    }

    // ------------------------------------------------------------------ outils
    private static function chevauchement(string $siteId, string $articleId, string $du, string $au): \Illuminate\Database\Query\Builder
    {
        return DB::table('prets.reservations as r')->where('r.site_id', $siteId)->where('r.article_id', $articleId)
            ->where('r.statut', 'ACTIVE')->where('r.du', '<=', $au)->where('r.au', '>=', $du);
    }

    /** Ce que le site possède de cet article : en magasin (hors quarantaine) et chez les agents. */
    public static function possede(string $siteId, string $articleId): int
    {
        $magasin = DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->where('s.site_id', $siteId)->where('s.article_id', $articleId)->where('e.type_emplacement', '<>', 'QUARANTAINE')->sum('s.quantite');
        $prete = DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id')
            ->where('p.site_id', $siteId)->where('p.statut', 'EN_COURS')->where('l.article_id', $articleId)
            ->sum(DB::raw('l.quantite - l.quantite_rendue - l.quantite_perdue'));

        return Quantites::milliemes($magasin ?? 0) + Quantites::milliemes($prete ?? 0);
    }

    private static function requete(): \Illuminate\Database\Query\Builder
    {
        return DB::table('prets.reservations as r')->join('catalogue.articles as a', 'a.id', '=', 'r.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')->join('socle.sites as si', 'si.id', '=', 'r.site_id')
            ->leftJoin('stock.series as s', 's.id', '=', 'r.serie_id')->leftJoin('prets.prets as p', 'p.id', '=', 'r.pret_id')
            ->leftJoin('socle.demandeurs as d', 'd.id', '=', 'r.demandeur_id')
            ->select('r.*', 'a.reference', 'a.designation', 'a.mode_suivi', 'a.type_article', 'u.id as unite_id', 'u.code as unite',
                'u.decimales', 'si.code as site_code', 's.numero as serie', 'p.numero as pret_numero', 'd.nom as agent_nom',
                'd.matricule', 'd.fonction', 'd.direction_id');
    }

    private static function versTableau(object $r): array
    {
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $du = substr($r->du, 0, 10);
        $au = substr($r->au, 0, 10);

        return [
            'id' => $r->id, 'site_id' => $r->site_id, 'site_code' => $r->site_code, 'article_id' => $r->article_id,
            'reference' => $r->reference, 'designation' => $r->designation, 'unite' => $r->unite, 'serie_id' => $r->serie_id,
            'serie' => $r->serie, 'quantite' => (float) $r->quantite, 'demandeur_id' => $r->demandeur_id, 'agent' => $r->agent,
            'du' => $du, 'au' => $au, 'motif' => $r->motif, 'statut' => $r->statut, 'pret_id' => $r->pret_id, 'pret' => $r->pret_numero,
            'moment' => $r->statut !== 'ACTIVE' ? null : ($au < $aujourdhui ? 'PASSEE' : ($du <= $aujourdhui ? 'EN_COURS' : 'A_VENIR')),
            'motif_annulation' => $r->motif_annulation,
            // Pour pré-remplir un nouveau prêt
            'article' => ['id' => $r->article_id, 'reference' => $r->reference, 'designation' => $r->designation, 'mode_suivi' => $r->mode_suivi,
                'type_article' => $r->type_article, 'actif' => true, 'famille' => null, 'fournisseur' => null,
                'unite' => ['id' => $r->unite_id, 'code' => $r->unite, 'decimales' => (int) $r->decimales]],
            'demandeur' => ['id' => $r->demandeur_id, 'nom' => $r->agent_nom, 'matricule' => $r->matricule, 'fonction' => $r->fonction,
                'direction_id' => $r->direction_id],
        ];
    }

    private static function date(string $d): string
    {
        return Dates::jour(substr($d, 0, 10))->format('d/m/Y');
    }
}
