<?php

namespace App\Modules\Analyses\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lecture des résultats du module d'analyse (schéma « analyses »), site par site selon les droits,
 * et application des seuils recommandés (après accord : rien n'est changé sans action d'un utilisateur).
 */
class Analyses
{
    private const PERM = 'analyses.consulter';

    public function __construct(private readonly Seuils $seuils) {}

    /** Dernier passage du programme d'analyse (et le dernier réussi, si différent). */
    public static function etat(): array
    {
        $sortie = fn ($e) => $e === null ? null : ['id' => $e->id, 'debut' => Carbon::parse($e->debut)->toIso8601String(),
            'fin' => $e->fin ? Carbon::parse($e->fin)->toIso8601String() : null, 'statut' => $e->statut, 'version' => $e->version,
            'bilan' => $e->bilan ? json_decode($e->bilan, true) : null, 'erreur' => $e->erreur ? mb_substr($e->erreur, 0, 500) : null];
        $dernier = DB::table('analyses.executions')->orderByDesc('debut')->first();
        $reussi = DB::table('analyses.executions')->where('statut', 'REUSSIE')->orderByDesc('debut')->first();

        return ['dernier' => $sortie($dernier), 'dernier_reussi' => $sortie($reussi),
            'a_jour' => $reussi !== null && Carbon::parse($reussi->debut)->gt(now()->subHours(36))];
    }

    private function site(Connecte $c, string $siteId): void
    {
        if (! $c->droits()->aSurSite(self::PERM, $siteId)) {
            throw ErreurMetier::introuvable('Site introuvable.');
        }
    }

    /**
     * Sites lus : celui demandé, ou (sans site) tous ceux que l'utilisateur voit. null = tous les sites.
     * @return string[]|null
     */
    private function perimetre(Connecte $c, ?string $siteId): ?array
    {
        if ($siteId) {
            $this->site($c, $siteId);

            return [strtolower($siteId)];
        }
        $sites = $c->droits()->sites(self::PERM);

        return $sites === '*' ? null : array_values((array) $sites);
    }

    private static function dans($q, string $colonne, ?array $sites)
    {
        return $sites === null ? $q : $q->whereIn($colonne, $sites);
    }

    private static function avecSite(string $table)
    {
        return self::avecArticle($table)->join('socle.sites as si', 'si.id', '=', 'x.site_id');
    }

    private static function avecArticle(string $table)
    {
        return DB::table("analyses.{$table} as x")->join('catalogue.articles as a', 'a.id', '=', 'x.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id');
    }

    // ------------------------------------------------------------------ tableau de bord d'un site

    public function tableauDeBord(Connecte $c, ?string $siteId): array
    {
        $sites = $this->perimetre($c, $siteId);
        $couverture = self::dans(DB::table('analyses.couverture as x'), 'x.site_id', $sites)
            ->leftJoin('analyses.seuils_recommandes as s', fn ($j) => $j->on('s.site_id', '=', 'x.site_id')->on('s.article_id', '=', 'x.article_id'))
            ->selectRaw('count(*) as articles, coalesce(sum(x.valeur_stock), 0) as valeur_stock,
                         count(*) filter (where x.dormant) as dormants, coalesce(sum(x.valeur_stock) filter (where x.dormant), 0) as valeur_dormante,
                         count(*) filter (where x.jours_couverture is not null and x.jours_couverture < coalesce(s.delai_jours, 30)) as risque_rupture')
            ->first();
        $abc = self::dans(DB::table('analyses.classification'), 'site_id', $sites)->groupBy('classe_abc')
            ->selectRaw('classe_abc, count(*) as n, sum(valeur_12_mois) as valeur')->get()->keyBy('classe_abc');
        $conso = self::dans(DB::table('analyses.consommations_mensuelles'), 'site_id', $sites)
            ->where('mois', '>=', now('Africa/Brazzaville')->startOfMonth()->subMonths(12)->toDateString())
            ->groupBy('mois')->orderBy('mois')->selectRaw('mois, sum(valeur) as valeur, sum(nb_sorties) as sorties')->get();
        $seuils = self::dans(DB::table('analyses.seuils_recommandes'), 'site_id', $sites)
            ->selectRaw('count(*) as n, count(*) filter (where minimum_actuel is null) as sans_seuil,
                         count(*) filter (where minimum_actuel is not null and (minimum_actuel < minimum * 0.8 or minimum_actuel > minimum * 1.2)) as a_revoir')
            ->first();

        return [
            'analyse' => self::etat(),
            'stock' => ['articles' => (int) $couverture->articles, 'valeur' => round((float) $couverture->valeur_stock, 2),
                'dormants' => (int) $couverture->dormants, 'valeur_dormante' => round((float) $couverture->valeur_dormante, 2),
                'risque_rupture' => (int) $couverture->risque_rupture],
            'abc' => collect(['A', 'B', 'C'])->mapWithKeys(fn ($k) => [$k => ['articles' => (int) ($abc[$k]->n ?? 0),
                'valeur_12_mois' => round((float) ($abc[$k]->valeur ?? 0), 2)]])->all(),
            'consommation_mensuelle' => $conso->map(fn ($m) => ['mois' => substr($m->mois, 0, 7), 'valeur' => round((float) $m->valeur, 2),
                'sorties' => (int) $m->sorties])->all(),
            'seuils' => ['recommandes' => (int) $seuils->n, 'articles_sans_seuil' => (int) $seuils->sans_seuil, 'a_revoir' => (int) $seuils->a_revoir],
        ];
    }

    // ------------------------------------------------------------------ listes

    /** ?classe_abc=&classe_xyz= */
    public function classification(Connecte $c, ?string $siteId, array $f): array
    {
        $q = self::dans(self::avecSite('classification'), 'x.site_id', $this->perimetre($c, $siteId));
        foreach (['classe_abc', 'classe_xyz'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("x.{$champ}", $v);
            }
        }

        return $q->orderBy('x.classe_abc')->orderBy('x.part_cumulee')->limit(2000)
            ->get(['x.*', 'a.reference', 'a.designation', 'u.code as unite', 'si.code as site'])
            ->map(fn ($x) => ['site_id' => $x->site_id, 'site' => $x->site, 'article_id' => $x->article_id, 'reference' => $x->reference, 'designation' => $x->designation, 'unite' => $x->unite,
                'classe_abc' => $x->classe_abc, 'classe_xyz' => $x->classe_xyz, 'classe' => $x->classe_abc.$x->classe_xyz,
                'valeur_12_mois' => (float) $x->valeur_12_mois, 'quantite_12_mois' => (float) $x->quantite_12_mois,
                'part_cumulee' => (float) $x->part_cumulee,
                'coefficient_variation' => $x->coefficient_variation === null ? null : (float) $x->coefficient_variation,
                'mois_avec_sortie' => (int) $x->mois_avec_sortie])->all();
    }

    /** Historique de consommation (24 mois) et prévision d'un article : de quoi tracer la courbe. */
    public function article(Connecte $c, ?string $siteId, string $articleId): array
    {
        if (! $siteId) {
            return $this->articleTousSites($c, $articleId);
        }
        $this->site($c, $siteId);
        $a = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')->where('a.id', $articleId)
            ->first(['a.id', 'a.reference', 'a.designation', 'u.code as unite']) ?? throw ErreurMetier::introuvable('Article introuvable.');
        $cle = fn ($q) => $q->where('site_id', $siteId)->where('article_id', $articleId);

        return [
            'article_id' => $a->id, 'reference' => $a->reference, 'designation' => $a->designation, 'unite' => $a->unite,
            'historique' => $cle(DB::table('analyses.consommations_mensuelles'))->orderBy('mois')->get(['mois', 'quantite', 'valeur', 'nb_sorties'])
                ->map(fn ($m) => ['mois' => substr($m->mois, 0, 7), 'quantite' => (float) $m->quantite, 'valeur' => (float) $m->valeur,
                    'sorties' => (int) $m->nb_sorties])->all(),
            'prevision' => $cle(DB::table('analyses.previsions'))->orderBy('mois')->get(['mois', 'quantite', 'methode', 'erreur_relative'])
                ->map(fn ($p) => ['mois' => substr($p->mois, 0, 7), 'quantite' => (float) $p->quantite, 'methode' => $p->methode,
                    'erreur_relative' => $p->erreur_relative === null ? null : (float) $p->erreur_relative])->all(),
            'classification' => $cle(DB::table('analyses.classification'))->first(['classe_abc', 'classe_xyz']),
            'couverture' => $cle(DB::table('analyses.couverture'))->first(),
            'seuil_recommande' => $cle(DB::table('analyses.seuils_recommandes'))->first(),
        ];
    }

    /** Un article sur tous les sites visibles : sorties et prévisions additionnées, stock et couverture d'ensemble. */
    private function articleTousSites(Connecte $c, string $articleId): array
    {
        $sites = $this->perimetre($c, null);
        $a = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')->where('a.id', $articleId)
            ->first(['a.id', 'a.reference', 'a.designation', 'u.code as unite']) ?? throw ErreurMetier::introuvable('Article introuvable.');
        $de = fn (string $table) => self::dans(DB::table("analyses.{$table}"), 'site_id', $sites)->where('article_id', $articleId);
        $couv = $de('couverture')->selectRaw('sum(stock) as stock, sum(consommation_jour) as consommation_jour, bool_and(dormant) as dormant, count(*) as n')->first();
        $jours = $couv && (float) $couv->consommation_jour > 0 ? (int) floor((float) $couv->stock / (float) $couv->consommation_jour) : null;
        $methode = $de('previsions')->value('methode');

        return [
            'article_id' => $a->id, 'reference' => $a->reference, 'designation' => $a->designation, 'unite' => $a->unite,
            'historique' => $de('consommations_mensuelles')->groupBy('mois')->orderBy('mois')
                ->selectRaw('mois, sum(quantite) as quantite, sum(valeur) as valeur, sum(nb_sorties) as nb_sorties')->get()
                ->map(fn ($m) => ['mois' => substr($m->mois, 0, 7), 'quantite' => (float) $m->quantite, 'valeur' => (float) $m->valeur,
                    'sorties' => (int) $m->nb_sorties])->all(),
            'prevision' => $de('previsions')->groupBy('mois')->orderBy('mois')->selectRaw('mois, sum(quantite) as quantite')->get()
                ->map(fn ($p) => ['mois' => substr($p->mois, 0, 7), 'quantite' => (float) $p->quantite, 'methode' => $methode ?? 'somme des sites',
                    'erreur_relative' => null])->all(),
            'classification' => null,
            'couverture' => $couv && (int) $couv->n > 0 ? ['stock' => (float) $couv->stock, 'consommation_jour' => (float) $couv->consommation_jour,
                'jours_couverture' => $jours, 'dormant' => (bool) $couv->dormant] : null,
            'seuil_recommande' => null,
            'par_site' => $de('couverture')->join('socle.sites as si', 'si.id', '=', 'site_id')->orderBy('si.code')
                ->get(['si.code as site', 'stock', 'consommation_jour', 'jours_couverture', 'dormant'])
                ->map(fn ($x) => ['site' => $x->site, 'stock' => (float) $x->stock, 'consommation_jour' => (float) $x->consommation_jour,
                    'jours_couverture' => $x->jours_couverture === null ? null : (int) $x->jours_couverture, 'dormant' => (bool) $x->dormant])->all(),
        ];
    }

    /** ?dormants=1 ; ?rupture=1 : couverture plus courte que le délai d'approvisionnement */
    public function couverture(Connecte $c, ?string $siteId, array $f): array
    {
        $q = self::dans(self::avecSite('couverture'), 'x.site_id', $this->perimetre($c, $siteId))
            ->leftJoin('analyses.seuils_recommandes as s', fn ($j) => $j->on('s.site_id', '=', 'x.site_id')->on('s.article_id', '=', 'x.article_id'))
            ->leftJoin('analyses.classification as k', fn ($j) => $j->on('k.site_id', '=', 'x.site_id')->on('k.article_id', '=', 'x.article_id'));
        if ($f['dormants'] ?? false) {
            $q->where('x.dormant', true)->orderByDesc('x.valeur_stock');
        } elseif ($f['rupture'] ?? false) {
            $q->whereNotNull('x.jours_couverture')->whereRaw('x.jours_couverture < coalesce(s.delai_jours, 30)')->orderBy('x.jours_couverture');
        } else {
            $q->orderByRaw('x.jours_couverture nulls last');
        }

        return $q->limit(2000)->get(['x.*', 'a.reference', 'a.designation', 'u.code as unite', 's.delai_jours', 'k.classe_abc', 'si.code as site'])
            ->map(fn ($x) => ['site_id' => $x->site_id, 'site' => $x->site, 'article_id' => $x->article_id, 'reference' => $x->reference, 'designation' => $x->designation, 'unite' => $x->unite,
                'classe_abc' => $x->classe_abc, 'stock' => (float) $x->stock, 'valeur_stock' => (float) $x->valeur_stock,
                'consommation_jour' => (float) $x->consommation_jour, 'jours_couverture' => $x->jours_couverture === null ? null : (int) $x->jours_couverture,
                'delai_jours' => $x->delai_jours === null ? null : (int) $x->delai_jours,
                'derniere_sortie' => $x->derniere_sortie, 'derniere_entree' => $x->derniere_entree, 'dormant' => (bool) $x->dormant])->all();
    }

    /** ?a_revoir=1 : seulement les articles sans seuil ou dont le minimum s'écarte de plus de 20 % */
    public function seuilsRecommandes(Connecte $c, ?string $siteId, bool $aRevoir): array
    {
        $q = self::dans(self::avecSite('seuils_recommandes'), 'x.site_id', $this->perimetre($c, $siteId));
        if ($aRevoir) {
            $q->where(fn ($w) => $w->whereNull('x.minimum_actuel')
                ->orWhereRaw('x.minimum_actuel < x.minimum * 0.8 or x.minimum_actuel > x.minimum * 1.2'));
        }

        return $q->orderBy('a.reference')->orderBy('si.code')->limit(2000)->get(['x.*', 'a.reference', 'a.designation', 'u.code as unite', 'si.code as site'])
            ->map(fn ($x) => ['site_id' => $x->site_id, 'site' => $x->site, 'article_id' => $x->article_id, 'reference' => $x->reference, 'designation' => $x->designation, 'unite' => $x->unite,
                'minimum' => (float) $x->minimum, 'maximum' => (float) $x->maximum, 'stock_securite' => (float) $x->stock_securite,
                'consommation_mois' => (float) $x->consommation_mois, 'delai_jours' => (int) $x->delai_jours, 'origine_delai' => $x->origine_delai,
                'minimum_actuel' => $x->minimum_actuel === null ? null : (float) $x->minimum_actuel,
                'maximum_actuel' => $x->maximum_actuel === null ? null : (float) $x->maximum_actuel])->all();
    }

    /** Applique les seuils recommandés choisis (mêmes contrôles et même journal que la saisie à la main). */
    public function appliquerSeuils(Connecte $c, string $siteId, array $articleIds): array
    {
        $this->site($c, $siteId);
        $recommandes = DB::table('analyses.seuils_recommandes')->where('site_id', $siteId)->whereIn('article_id', $articleIds)->get();
        if ($recommandes->count() !== count(array_unique($articleIds))) {
            throw ErreurMetier::regle('SANS_RECOMMANDATION', 'Certains articles n\'ont pas de seuil recommandé sur ce site.');
        }

        return DB::transaction(fn () => $recommandes->map(fn ($r) => $this->seuils->definir($c, ['site_id' => $siteId,
            'article_id' => $r->article_id, 'minimum' => (float) $r->minimum, 'maximum' => (float) $r->maximum]))->all());
    }

    /** Coûts des véhicules du site sur 12 mois : total par véhicule et détail mensuel. */
    public function parc(Connecte $c, ?string $siteId): array
    {
        $lignes = self::dans(DB::table('analyses.couts_vehicules as x')->join('parc.vehicules as v', 'v.id', '=', 'x.vehicule_id')
            ->join('socle.sites as si', 'si.id', '=', 'v.site_id'), 'v.site_id', $this->perimetre($c, $siteId))
            ->orderBy('v.immatriculation')->orderBy('x.mois')
            ->get(['x.*', 'v.immatriculation', 'v.marque', 'v.modele', 'v.statut', 'si.code as site']);
        $vehicules = [];
        foreach ($lignes->groupBy('vehicule_id') as $id => $mois) {
            $v = $mois->first();
            $total = $mois->sum(fn ($m) => (float) $m->carburant + (float) $m->entretiens + (float) $m->sinistres);
            $km = $mois->sum('km');
            $vehicules[] = [
                'vehicule_id' => $id, 'site' => $v->site, 'immatriculation' => $v->immatriculation, 'marque' => $v->marque, 'modele' => $v->modele, 'statut' => $v->statut,
                'carburant' => round($mois->sum(fn ($m) => (float) $m->carburant), 2), 'entretiens' => round($mois->sum(fn ($m) => (float) $m->entretiens), 2),
                'sinistres' => round($mois->sum(fn ($m) => (float) $m->sinistres), 2), 'total' => round($total, 2), 'km' => (int) $km,
                'cout_km' => $km > 0 ? round($total / $km, 2) : null,
                'mois' => $mois->map(fn ($m) => ['mois' => substr($m->mois, 0, 7), 'carburant' => (float) $m->carburant, 'entretiens' => (float) $m->entretiens,
                    'sinistres' => (float) $m->sinistres, 'km' => (int) $m->km, 'cout_km' => $m->cout_km === null ? null : (float) $m->cout_km,
                    'consommation_l100' => $m->consommation_l100 === null ? null : (float) $m->consommation_l100])->values()->all(),
            ];
        }
        usort($vehicules, fn ($a, $b) => $b['total'] <=> $a['total']);

        return $vehicules;
    }
}
