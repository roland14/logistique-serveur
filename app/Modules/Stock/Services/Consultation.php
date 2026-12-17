<?php

namespace App\Modules\Stock\Services;

use App\Modules\Achats\Services\SuiviReception;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Models\Piece;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Consultation : état du stock, stock par emplacement, fiche de stock, liste et détail des bons.
 * Tout est limité aux sites où l'utilisateur a « stock.consulter » ; un site hors périmètre répond comme un site inexistant.
 */
class Consultation
{
    private const PERM = 'stock.consulter';

    private static function siteConsultable(Connecte $c, string $siteId): Site
    {
        $siteId = strtolower($siteId);
        $site = Site::find($siteId);
        if ($site === null || ! $c->droits()->aSurSite(self::PERM, $siteId)) {
            throw ErreurMetier::introuvable('Site introuvable.');
        }

        return $site;
    }

    // ------------------------------------------------------------------ état du stock
    /** Une ligne par site et article : quantité totale, dont quarantaine, disponible. */
    public function etat(Connecte $c, array $f): Builder
    {
        $q = DB::table('stock.stocks as s')
            ->join('socle.sites as si', 'si.id', '=', 's.site_id')
            ->join('catalogue.articles as a', 'a.id', '=', 's.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->leftJoin('catalogue.familles as fa', 'fa.id', '=', 'a.famille_id')
            ->leftJoin('stock.couts as co', fn ($j) => $j->on('co.site_id', '=', 's.site_id')->on('co.article_id', '=', 's.article_id'))
            ->groupBy('si.id', 'si.code', 'a.id', 'a.reference', 'a.designation', 'u.code', 'fa.nom', 'co.valeur')
            ->select('si.id as site_id', 'si.code as site', 'a.id as article_id', 'a.reference', 'a.designation',
                'u.code as unite', 'fa.nom as famille', 'co.valeur', DB::raw('sum(s.quantite) as quantite'),
                DB::raw("sum(case when e.type_emplacement = 'QUARANTAINE' then s.quantite else 0 end) as quarantaine"));
        $c->droits()->filtrerSites($q, self::PERM, 's.site_id');
        if ($siteId = $f['site_id'] ?? null) {
            self::siteConsultable($c, $siteId);
            $q->where('s.site_id', $siteId);
        }
        foreach (array_filter(explode(' ', Texte::pourRecherche($f['recherche'] ?? null))) as $terme) {
            $q->where('a.texte_recherche', 'like', '%'.addcslashes($terme, '%_\\').'%');
        }
        if ($familleId = $f['famille_id'] ?? null) {
            $q->where(fn ($w) => $w->where('a.famille_id', $familleId)
                ->orWhereIn('a.famille_id', DB::table('catalogue.familles')->where('parent_id', $familleId)->select('id')));
        }
        if (! ($f['avec_zero'] ?? false)) {
            $q->havingRaw('sum(s.quantite) > 0');
        }

        return $q->orderBy('si.code')->orderBy('a.reference');
    }

    public static function ligneEtat(object $r): array
    {
        $quantite = Quantites::nombre($r->quantite);
        $quarantaine = Quantites::nombre($r->quarantaine);
        $reserve = Reservations::quantite($r->site_id, $r->article_id) / 1000;
        $valeur = round((float) ($r->valeur ?? 0), 2);

        return [
            'site_id' => $r->site_id, 'site' => $r->site, 'article_id' => $r->article_id, 'reference' => $r->reference,
            'designation' => $r->designation, 'unite' => $r->unite, 'famille' => $r->famille,
            'quantite' => $quantite, 'quarantaine' => $quarantaine, 'reserve' => $reserve,
            'disponible' => round(max(0, $quantite - $quarantaine - $reserve), 3),
            'cump' => $quantite > 0 ? round($valeur / $quantite, 2) : 0.0, 'valeur' => $valeur,
        ];
    }

    /** Où se trouve un article sur un site (emplacements non vides, dans l'ordre de prélèvement). */
    public function parEmplacement(Connecte $c, Article $article, string $siteId): array
    {
        self::siteConsultable($c, $siteId);

        // Une ligne par emplacement et par lot (le lot qui périme en premier d'abord), avec les numéros de série présents.
        $series = DB::table('stock.series')->where('article_id', $article->id)->where('site_id', $siteId)->where('statut', 'EN_STOCK')
            ->orderBy('numero')->get(['emplacement_id', 'numero'])->groupBy('emplacement_id');

        return DB::table('stock.stocks as s')
            ->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->leftJoin('stock.lots as l', 'l.id', '=', 's.lot_id')
            ->where('s.site_id', $siteId)->where('s.article_id', $article->id)->where('s.quantite', '>', 0)
            ->orderBy('e.ordre_prelevement')->orderBy('e.code')->orderByRaw('l.date_peremption nulls last')->orderBy('l.numero')
            ->get(['e.id', 'e.code', 'e.type_emplacement', 's.quantite', 'l.numero as lot', 'l.date_peremption'])
            ->map(fn ($r) => ['emplacement_id' => $r->id, 'emplacement' => $r->code, 'type_emplacement' => $r->type_emplacement,
                              'lot' => $r->lot, 'date_peremption' => $r->date_peremption ? substr($r->date_peremption, 0, 10) : null,
                              'quantite' => Quantites::nombre($r->quantite),
                              'series' => ($series[$r->id] ?? collect())->pluck('numero')->all()])->all();
    }

    // ------------------------------------------------------------------ stock disponible
    /**
     * Pour un article, par site visible : physique, bloqué en quarantaine, disponible (physique - quarantaine)
     * et en transit vers ce site (expédié par un autre site, pas encore réceptionné).
     */
    public function disponible(Connecte $c, Article $article, ?string $siteId): array
    {
        if ($siteId) {
            self::siteConsultable($c, $siteId);
        }
        $stock = DB::table('stock.stocks as s')
            ->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->where('s.article_id', $article->id)->when($siteId, fn ($q) => $q->where('s.site_id', $siteId))
            ->groupBy('s.site_id')
            ->select('s.site_id', DB::raw('sum(s.quantite) as quantite'),
                DB::raw("sum(case when e.type_emplacement = 'QUARANTAINE' then s.quantite else 0 end) as quarantaine"));
        $c->droits()->filtrerSites($stock, self::PERM, 's.site_id');
        $transit = DB::table('stock.transfert_lignes as l')
            ->join('stock.transferts as t', 't.id', '=', 'l.transfert_id')
            ->where('t.statut', 'EN_TRANSIT')->where('l.article_id', $article->id)
            ->when($siteId, fn ($q) => $q->where('t.site_arrivee_id', $siteId))
            ->groupBy('t.site_arrivee_id')
            ->select('t.site_arrivee_id as site_id', DB::raw('sum(l.quantite_expediee) as en_transit'));
        $c->droits()->filtrerSites($transit, self::PERM, 't.site_arrivee_id');

        $parSite = [];
        foreach ($stock->get() as $r) {
            $parSite[$r->site_id] = ['quantite' => Quantites::milliemes($r->quantite), 'quarantaine' => Quantites::milliemes($r->quarantaine),
                                     'en_transit' => 0];
        }
        foreach ($transit->get() as $r) {
            $parSite[$r->site_id] ??= ['quantite' => 0, 'quarantaine' => 0, 'en_transit' => 0];
            $parSite[$r->site_id]['en_transit'] = Quantites::milliemes($r->en_transit);
        }
        $codes = DB::table('socle.sites')->whereIn('id', array_keys($parSite))->pluck('code', 'id');
        $unite = Unite::whereKey($article->unite_id)->value('code');
        $lignes = [];
        foreach ($parSite as $id => $v) {
            $disponible = max(0, $v['quantite'] - $v['quarantaine'] - ($reserve = Reservations::quantite($id, $article->id)));
            $lignes[] = [
                'site_id' => $id,
                'site' => $codes[$id] ?? null,
                'quantite' => $v['quantite'] / 1000,
                'quarantaine' => $v['quarantaine'] / 1000,
                'reserve' => $reserve / 1000,
                'disponible' => $disponible / 1000,
                'disponible_en_conditionnements' => Conditionnements::decomposer($article->id, $disponible, $unite),   // « 12 CARTON + 5 U »
                'en_transit' => $v['en_transit'] / 1000,
            ];
        }
        usort($lignes, fn ($a, $b) => strcmp((string) $a['site'], (string) $b['site']));

        return [
            'article_id' => $article->id,
            'reference' => $article->reference,
            'designation' => $article->designation,
            'unite' => $unite,
            'conditionnements' => Conditionnements::lister($article->id, actifsSeulement: true),
            'total_disponible' => array_sum(array_column($lignes, 'disponible')),
            'sites' => $lignes,
        ];
    }

    // ------------------------------------------------------------------ valeur du stock
    /** Valeur du stock au CUMP : par site, et par famille pour un site donné. */
    public function valorisation(Connecte $c, ?string $siteId): array
    {
        $q = DB::table('stock.couts as co')->join('socle.sites as si', 'si.id', '=', 'co.site_id')->where('co.quantite', '>', 0);
        $c->droits()->filtrerSites($q, self::PERM, 'co.site_id');
        if ($siteId) {
            self::siteConsultable($c, $siteId);
            $q->where('co.site_id', $siteId);
        }
        $sites = (clone $q)->groupBy('si.id', 'si.code', 'si.nom')->orderBy('si.code')
            ->get(['si.id', 'si.code', 'si.nom', DB::raw('count(*) as nb_articles'), DB::raw('sum(co.valeur) as valeur')])
            ->map(fn ($s) => ['site_id' => $s->id, 'site' => $s->code, 'nom' => $s->nom, 'nb_articles' => (int) $s->nb_articles,
                              'valeur' => round((float) $s->valeur, 2)])->all();
        $familles = $siteId === null ? [] : (clone $q)->join('catalogue.articles as a', 'a.id', '=', 'co.article_id')
            ->leftJoin('catalogue.familles as f', 'f.id', '=', 'a.famille_id')
            ->groupBy('f.id', 'f.nom')->orderByDesc(DB::raw('sum(co.valeur)'))
            ->get(['f.id', 'f.nom', DB::raw('count(*) as nb_articles'), DB::raw('sum(co.valeur) as valeur')])
            ->map(fn ($f) => ['famille_id' => $f->id, 'famille' => $f->nom ?? 'Sans famille', 'nb_articles' => (int) $f->nb_articles,
                              'valeur' => round((float) $f->valeur, 2)])->all();

        return ['devise' => 'XAF', 'total' => round(array_sum(array_column($sites, 'valeur')), 2), 'sites' => $sites, 'familles' => $familles];
    }

    // ------------------------------------------------------------------ fiche de stock
    /** Tous les mouvements d'un article sur un site, avec le solde après chaque mouvement. */
    public function fiche(Connecte $c, Article $article, string $siteId, ?string $du, ?string $au): array
    {
        $site = self::siteConsultable($c, $siteId);
        $initial = 0;
        if ($du) {
            $initial = Quantites::milliemes(DB::table('stock.mouvements')
                ->where('article_id', $article->id)->where('site_id', $site->id)->where('date_mouvement', '<', $du)
                ->value(DB::raw('coalesce(sum(sens * quantite), 0)')) ?? 0);
        }
        $mouvements = DB::table('stock.mouvements as m')
            ->join('stock.pieces as p', 'p.id', '=', 'm.piece_id')
            ->join('stock.emplacements as e', 'e.id', '=', 'm.emplacement_id')
            ->leftJoin('stock.lots as l', 'l.id', '=', 'm.lot_id')
            ->where('m.article_id', $article->id)->where('m.site_id', $site->id)
            ->when($du, fn ($q) => $q->where('m.date_mouvement', '>=', $du))
            ->when($au, fn ($q) => $q->where('m.date_mouvement', '<=', $au))
            ->orderBy('m.date_mouvement')->orderBy('m.sequence')
            ->get(['m.date_mouvement', 'm.sens', 'm.quantite', 'p.id as piece_id', 'p.numero', 'p.type_piece', 'p.nature',
                   'p.fournisseur', 'p.beneficiaire', 'p.demandeur', 'e.code as emplacement', 'l.numero as lot',
                   'm.cout_unitaire', 'm.valeur']);

        $solde = $initial;
        $entrees = 0;
        $sorties = 0;
        $lignes = [];
        foreach ($mouvements as $m) {
            $q = Quantites::milliemes($m->quantite);
            $solde += (int) $m->sens * $q;
            if ((int) $m->sens > 0) {
                $entrees += $q;
            } else {
                $sorties += $q;
            }
            $lignes[] = [
                'date' => substr($m->date_mouvement, 0, 10),
                'piece_id' => $m->piece_id,
                'numero' => $m->numero,
                'type_piece' => $m->type_piece,
                'nature' => Piece::libelleNature($m->nature),
                'tiers' => $m->fournisseur ?? $m->beneficiaire ?? $m->demandeur,
                'emplacement' => $m->emplacement,
                'lot' => $m->lot,
                'entree' => (int) $m->sens > 0 ? $q / 1000 : null,
                'sortie' => (int) $m->sens < 0 ? $q / 1000 : null,
                'solde' => $solde / 1000,
                'cout_unitaire' => $m->cout_unitaire === null ? null : round((float) $m->cout_unitaire, 2),
                'valeur' => $m->valeur === null ? null : round((float) $m->valeur, 2),
            ];
        }

        return [
            'article_id' => $article->id,
            'reference' => $article->reference,
            'designation' => $article->designation,
            'unite' => Unite::whereKey($article->unite_id)->value('code'),
            'site_id' => $site->id,
            'site' => $site->code,
            'du' => $du,
            'au' => $au,
            'solde_initial' => $initial / 1000,
            'total_entrees' => $entrees / 1000,
            'total_sorties' => $sorties / 1000,
            'solde_final' => $solde / 1000,
            'lignes' => $lignes,
        ];
    }

    // ------------------------------------------------------------------ bons
    private static function requeteBons(): Builder
    {
        return DB::table('stock.pieces as p')
            ->join('socle.sites as si', 'si.id', '=', 'p.site_id')
            ->join('socle.utilisateurs as ut', 'ut.id', '=', 'p.cree_par')
            ->leftJoin('socle.directions as d', 'd.id', '=', 'p.direction_id')
            ->leftJoin('stock.emplois as em', 'em.id', '=', 'p.emploi_id')
            ->select('p.*', 'si.code as site', 'ut.nom_complet as auteur', 'd.nom as direction', 'em.libelle as emploi',
                DB::raw('(select count(*) from stock.mouvements m where m.piece_id = p.id) as nb_lignes'));
    }

    public function bons(Connecte $c, array $f): Builder
    {
        $q = self::requeteBons();
        $c->droits()->filtrerSites($q, self::PERM, 'p.site_id');
        if ($siteId = $f['site_id'] ?? null) {
            self::siteConsultable($c, $siteId);
            $q->where('p.site_id', $siteId);
        }
        foreach (['type_piece', 'statut', 'nature'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("p.{$champ}", $v);
            }
        }
        if ($du = $f['du'] ?? null) {
            $q->where('p.date_piece', '>=', $du);
        }
        if ($au = $f['au'] ?? null) {
            $q->where('p.date_piece', '<=', $au);
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('p.numero', 'ilike', $motif)->orWhere('p.fournisseur', 'ilike', $motif)
                ->orWhere('p.numero_bl', 'ilike', $motif)->orWhere('p.demandeur', 'ilike', $motif)
                ->orWhere('p.beneficiaire', 'ilike', $motif)->orWhere('p.projet', 'ilike', $motif));
        }

        return $q->orderByDesc('p.date_piece')->orderByDesc('p.numero');
    }

    /** Piste d'audit : qui a fait quoi, quand (journal d'audit, qui ne peut être ni modifié ni effacé). */
    public static function historique(string $entite, string $id): array
    {
        return DB::table('socle.journal_audit as j')
            ->leftJoin('socle.utilisateurs as u', 'u.id', '=', 'j.utilisateur_id')
            ->where('j.entite', $entite)->where('j.entite_id', $id)->orderBy('j.id')
            ->get(['j.horodatage', 'j.action', 'u.nom_complet as par', 'j.apres', 'j.adresse_ip'])
            ->map(fn ($h) => [
                'horodatage' => Carbon::parse($h->horodatage)->toIso8601String(),
                'action' => $h->action,
                'par' => $h->par,
                'details' => $h->apres ? json_decode($h->apres, true) : null,
                'adresse_ip' => $h->adresse_ip,
            ])->all();
    }

    public static function resumeBon(object $p): array
    {
        return [
            'id' => $p->id,
            'numero' => $p->numero,
            'type_piece' => $p->type_piece,
            'nature' => $p->nature,
            'libelle_nature' => Piece::libelleNature($p->nature),
            'site_id' => $p->site_id,
            'site' => $p->site,
            'date_piece' => substr($p->date_piece, 0, 10),
            'statut' => $p->statut,
            'nb_lignes' => (int) $p->nb_lignes,
            'fournisseur' => $p->fournisseur,
            'fournisseur_id' => $p->fournisseur_id ?? null,
            'numero_bl' => $p->numero_bl,
            'demandeur' => $p->demandeur,
            'beneficiaire' => $p->beneficiaire,
            'direction' => $p->direction,
            'projet' => $p->projet,
            'emploi_id' => $p->emploi_id ?? null,
            'emploi' => $p->emploi ?? null,
            'cree_par' => $p->auteur,
            'cree_le' => Carbon::parse($p->cree_le)->toIso8601String(),
        ];
    }

    /** $verifierDroits = false : bon que l'utilisateur vient de saisir (il le voit même sans « stock.consulter »). */
    public function bon(Connecte $c, string $pieceId, bool $verifierDroits = true): array
    {
        $p = self::requeteBons()->where('p.id', $pieceId)->first();
        if ($p === null || ($verifierDroits && ! $c->droits()->aSurSite(self::PERM, $p->site_id))) {
            throw ErreurMetier::introuvable('Bon introuvable.');
        }
        $numero = fn (?string $id) => $id ? DB::table('stock.pieces')->where('id', $id)->value('numero') : null;
        $lignes = DB::table('stock.mouvements as m')
            ->join('catalogue.articles as a', 'a.id', '=', 'm.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->join('stock.emplacements as e', 'e.id', '=', 'm.emplacement_id')
            ->leftJoin('stock.lots as l', 'l.id', '=', 'm.lot_id')
            ->where('m.piece_id', $p->id)->orderBy('m.ligne')
            ->get(['m.id', 'm.ligne', 'm.article_id', 'a.reference', 'a.designation', 'u.code as unite', 'm.emplacement_id',
                   'e.code as emplacement', 'm.sens', 'm.quantite', 'l.numero as lot', 'l.date_peremption', 'm.cout_unitaire', 'm.valeur']);
        $series = DB::table('stock.mouvement_series as ms')->join('stock.series as x', 'x.id', '=', 'ms.serie_id')
            ->whereIn('ms.mouvement_id', $lignes->pluck('id'))->orderBy('x.numero')->get(['ms.mouvement_id', 'x.numero'])
            ->groupBy('mouvement_id');
        $lignes = $lignes->map(fn ($l) => [
            ...collect((array) $l)->except('id')->all(),
            'sens' => (int) $l->sens,
            'quantite' => Quantites::nombre($l->quantite),
            'date_peremption' => $l->date_peremption ? substr($l->date_peremption, 0, 10) : null,
            'cout_unitaire' => $l->cout_unitaire === null ? null : round((float) $l->cout_unitaire, 2),
            'valeur' => $l->valeur === null ? null : round((float) $l->valeur, 2),
            'series' => ($series[$l->id] ?? collect())->pluck('numero')->all(),
        ])->all();

        return [
            ...self::resumeBon($p),
            'direction_id' => $p->direction_id,
            'reference_externe' => $p->reference_externe,
            'commentaire' => $p->commentaire,
            'piece_origine' => $numero($p->piece_origine_id),
            'annulee_par' => $numero($p->annulee_par_piece_id),
            'motif' => $p->motif,
            'motif_annulation' => $p->motif_annulation,
            'lignes' => $lignes,
            // Bon d'entrée issu d'une commande : commandé, déjà reçu, reçu par ce bon, reste à recevoir
            'suivi_commande' => $p->type_piece === 'BE' ? SuiviReception::pourBon($p->id) : null,
            'historique' => self::historique('piece', $p->id),
        ];
    }
}
