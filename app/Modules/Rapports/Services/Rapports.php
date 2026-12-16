<?php

namespace App\Modules\Rapports\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reporting du stock (comme le fichier Excel « État du stock national » et les rapports de consommation) :
 *  - synthèse nationale : par article, stock de chaque site, en transit, stock final, mouvements depuis une date ;
 *  - rapport de consommation (Kit d'installation, Matériel d'extension, Matériels d'exploitation…) : stock par site,
 *    consommation moyenne, stock minimum, de sécurité, d'alerte, jours restants et criticité.
 *
 * Règles (identiques partout) :
 *  - consommation = sorties validées de nature « sortie sur demande », « consommation interne » ou « autre sortie »
 *    (pas le rebut, ni les retours au fournisseur, ni les transferts entre sites), plus la consommation reprise du journal
 *    Excel (stock.historique_excel, lignes « consommation ») pour la période d'avant l'application ;
 *  - moyenne mensuelle = consommation des N derniers mois (rapports.mois_consommation, 6) ÷ N ;
 *  - consommation par jour = moyenne mensuelle ÷ 30 ;
 *  - délai d'appro = délai du fournisseur principal de l'article, sinon du fournisseur, sinon rapports.delai_appro (90 j) ;
 *  - délai de sécurité = rapports.delai_securite (45 j) ;
 *  - stock minimum = consommation/jour × délai d'appro ; stock de sécurité = consommation/jour × délai de sécurité ;
 *    stock d'alerte = minimum + sécurité ; jours restants = stock ÷ consommation/jour ;
 *  - criticité : jours restants ≤ délai d'appro → URGENT ; ≤ délai d'appro + sécurité → NECESSAIRE ; sinon SATISFAISANT ;
 *    sans consommation sur la période → SANS_CONSOMMATION.
 * Le stock compté est le stock utilisable (hors quarantaine), sur les sites que l'utilisateur voit.
 * Une seule requête SQL par rapport (la base est distante).
 */
class Rapports
{
    public const NATURES_CONSOMMATION = ['SORTIE_DEMANDE', 'CONSOMMATION_INTERNE', 'AUTRE_SORTIE'];

    public const CRITICITES = [
        'URGENT' => 'Approvisionnement urgent !',
        'NECESSAIRE' => 'Approvisionnement nécessaire',
        'SATISFAISANT' => 'Niveau satisfaisant',
        'SANS_CONSOMMATION' => 'Sans consommation',
        'OUTILLAGE' => 'Outillage (se prête)',
    ];

    // ------------------------------------------------------------------ listes de rapport

    public function liste(): array
    {
        return DB::table('catalogue.rapports as r')->where('r.actif', true)->orderBy('r.ordre')->orderBy('r.nom')
            ->get(['r.id', 'r.code', 'r.nom', DB::raw('(select count(*) from catalogue.rapports_articles ra where ra.rapport_id = r.id) as nb_articles')])
            ->map(fn ($r) => ['id' => $r->id, 'code' => $r->code, 'nom' => $r->nom, 'nb_articles' => (int) $r->nb_articles])->all();
    }

    public function creer(array $d): array
    {
        $code = Str::upper(Str::slug($d['nom'], '_'));
        $code = substr($code !== '' ? $code : 'RAPPORT', 0, 24);
        $base = $code;
        for ($i = 2; DB::table('catalogue.rapports')->where('code', $code)->exists(); $i++) {
            $code = "{$base}_{$i}";
        }
        $id = DB::table('catalogue.rapports')->insertGetId(['code' => $code, 'nom' => trim($d['nom']),
            'ordre' => (int) (DB::table('catalogue.rapports')->max('ordre') ?? 0) + 10], 'id');

        return ['id' => $id, 'code' => $code, 'nom' => trim($d['nom']), 'nb_articles' => 0];
    }

    public function ajouterArticles(string $rapportId, array $articleIds): int
    {
        self::rapport($rapportId);
        $ordre = (int) (DB::table('catalogue.rapports_articles')->where('rapport_id', $rapportId)->max('ordre') ?? 0);
        $lignes = [];
        foreach (array_unique(array_map('strtolower', $articleIds)) as $id) {
            $lignes[] = ['rapport_id' => $rapportId, 'article_id' => $id, 'ordre' => ++$ordre];
        }
        $connus = DB::table('catalogue.articles')->whereIn('id', array_column($lignes, 'article_id'))->count();
        if ($connus !== count($lignes)) {
            throw ErreurMetier::regle('ARTICLE_INCONNU', 'Un des articles est introuvable.');
        }

        return DB::table('catalogue.rapports_articles')->insertOrIgnore($lignes);
    }

    public function retirerArticle(string $rapportId, string $articleId): void
    {
        DB::table('catalogue.rapports_articles')->where('rapport_id', $rapportId)->where('article_id', $articleId)->delete();
    }

    private static function rapport(string $id): object
    {
        return DB::table('catalogue.rapports')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Rapport introuvable.');
    }

    // ------------------------------------------------------------------ rapport de consommation

    public function consommation(Connecte $c, string $rapportId): array
    {
        $rapport = self::rapport($rapportId);
        $sites = $this->sites($c);
        $lignes = $this->calcul($sites, ['rapport_id' => $rapportId], null);

        return ['rapport' => ['id' => $rapport->id, 'code' => $rapport->code, 'nom' => $rapport->nom], ...$this->entete($sites), 'lignes' => $lignes];
    }

    // ------------------------------------------------------------------ synthèse nationale

    /** $f : famille_id, sous_famille_id, criticite, depuis (date, défaut : 1er janvier) */
    public function synthese(Connecte $c, array $f): array
    {
        $sites = $this->sites($c);
        $depuis = $f['depuis'] ?? Dates::aujourdhui()->startOfYear()->toDateString();
        $lignes = $this->calcul($sites, $f, $depuis);
        if ($crit = $f['criticite'] ?? null) {
            $lignes = array_values(array_filter($lignes, fn ($l) => $l['criticite'] === $crit));
        }

        return [...$this->entete($sites), 'depuis' => $depuis, 'lignes' => $lignes];
    }

    // ------------------------------------------------------------------ calcul commun

    /** Sites lus : ceux où l'utilisateur consulte le stock (null = tous). */
    private function sites(Connecte $c): ?array
    {
        $s = $c->droits()->sites('stock.consulter');

        return $s === '*' ? null : array_values((array) $s);
    }

    private function entete(?array $sites): array
    {
        $q = DB::table('socle.sites')->where('actif', true)->orderBy('code');
        if ($sites !== null) {
            $q->whereIn('id', $sites);
        }
        $mois = max(1, (int) config('rapports.mois_consommation', 6));

        return [
            'sites' => $q->get(['id', 'code', 'nom'])->map(fn ($s) => (array) $s)->all(),
            'regles' => ['mois_consommation' => $mois, 'delai_securite' => (int) config('rapports.delai_securite', 45),
                'delai_appro_defaut' => (int) config('rapports.delai_appro', 90)],
            'calcule_le' => now()->toIso8601String(),
        ];
    }

    /**
     * @param  string[]|null  $sites
     * @param  array  $f  rapport_id | famille_id | sous_famille_id
     * @param  string|null  $depuis  avec une date : SI, entrées, sorties et autres mouvements depuis cette date (synthèse)
     */
    private function calcul(?array $sites, array $f, ?string $depuis): array
    {
        $mois = max(1, (int) config('rapports.mois_consommation', 6));
        $debutConso = Dates::aujourdhui()->subMonths($mois)->toDateString();
        $delaiDefaut = (int) config('rapports.delai_appro', 90);
        $securite = (int) config('rapports.delai_securite', 45);

        $b = [];
        $filtreArticles = '';
        if ($r = $f['rapport_id'] ?? null) {
            $filtreArticles .= ' and a.id in (select article_id from catalogue.rapports_articles where rapport_id = ?)';
            $b[] = $r;
        }
        if ($sf = $f['sous_famille_id'] ?? null) {
            $filtreArticles .= ' and a.famille_id = ?';
            $b[] = $sf;
        } elseif ($fa = $f['famille_id'] ?? null) {
            $filtreArticles .= ' and (a.famille_id = ? or a.famille_id in (select id from catalogue.familles where parent_id = ?))';
            array_push($b, $fa, $fa);
        }
        $filtreSites = '';
        $bSites = [];
        if ($sites !== null) {
            $filtreSites = $sites === [] ? ' and false' : ' and %s in ('.implode(',', array_fill(0, count($sites), '?')).')';
            $bSites = $sites;
        }
        $sitesDe = fn (string $col) => $sites === null ? '' : sprintf($filtreSites, $col);
        $natures = implode(',', array_fill(0, count(self::NATURES_CONSOMMATION), '?'));
        $ordre = isset($f['rapport_id'])
            ? '(select ordre from catalogue.rapports_articles where rapport_id = ? and article_id = art.id), art.reference'
            : 'art.famille, art.sous_famille, art.reference';

        $sql = "
            with art as (
                select a.id, a.reference, a.designation, u.code as unite, a.famille_id, a.type_article,
                       case when sf.parent_id is null then sf.nom else pf.nom end as famille,
                       case when sf.parent_id is null then null else sf.nom end as sous_famille,
                       coalesce(af.delai_jours, fo.delai_jours, {$delaiDefaut}) as delai
                  from catalogue.articles a
                  join catalogue.unites u on u.id = a.unite_id
                  left join catalogue.familles sf on sf.id = a.famille_id
                  left join catalogue.familles pf on pf.id = sf.parent_id
                  left join achats.articles_fournisseurs af on af.article_id = a.id and af.principal
                  left join achats.fournisseurs fo on fo.id = a.fournisseur_id
                 where a.actif {$filtreArticles}
            ),
            st as (
                select s.article_id, s.site_id, sum(s.quantite) as q
                  from stock.stocks s join stock.emplacements e on e.id = s.emplacement_id
                 where e.type_emplacement <> 'QUARANTAINE' and s.article_id in (select id from art) {$sitesDe('s.site_id')}
                 group by s.article_id, s.site_id
            ),
            co as (
                select u.article_id, u.site_id, sum(u.q) as q from (
                    select m.article_id, m.site_id, m.quantite as q
                      from stock.mouvements m join stock.pieces p on p.id = m.piece_id
                     where p.statut = 'VALIDE' and p.type_piece = 'BS' and p.nature in ({$natures}) and m.sens = -1
                       and m.date_mouvement >= ? and m.article_id in (select id from art) {$sitesDe('m.site_id')}
                    union all
                    -- matériel sorti puis rendu (retour sur bon de sortie) : la consommation est nette
                    select m.article_id, m.site_id, -m.quantite
                      from stock.mouvements m join stock.pieces p on p.id = m.piece_id
                     where p.statut = 'VALIDE' and p.type_piece = 'BE' and p.nature = 'RETOUR_SORTIE' and m.sens = 1
                       and m.date_mouvement >= ? and m.article_id in (select id from art) {$sitesDe('m.site_id')}
                    union all
                    -- consommation reprise du journal Excel (avant l'application)
                    select h.article_id, h.site_id, h.quantite
                      from stock.historique_excel h
                     where h.consommation and h.date_mouvement >= ? and h.article_id in (select id from art) {$sitesDe('h.site_id')}
                ) u
                 group by u.article_id, u.site_id
            ),
            tr as (
                select m.article_id, sum(m.quantite) as q
                  from stock.transferts t join stock.mouvements m on m.piece_id = t.piece_expedition_id
                 where t.statut = 'EN_TRANSIT' and m.article_id in (select id from art) {$sitesDe('t.site_depart_id')}
                 group by m.article_id
            ),
            pe as (
                select m.article_id,
                       sum(m.sens * m.quantite) as net,
                       sum(case when p.type_piece = 'BE' and p.statut = 'VALIDE' and m.sens = 1 then m.quantite else 0 end) as entrees,
                       sum(case when p.type_piece = 'BS' and p.statut = 'VALIDE' and m.sens = -1 then m.quantite else 0 end) as sorties
                  from stock.mouvements m join stock.pieces p on p.id = m.piece_id
                 where m.date_mouvement >= ? and m.article_id in (select id from art) {$sitesDe('m.site_id')}
                 group by m.article_id
            ),
            x as (
                select coalesce(st.article_id, co.article_id) as article_id, coalesce(st.site_id, co.site_id) as site_id,
                       coalesce(st.q, 0) as stock, coalesce(co.q, 0) as conso
                  from st full join co on co.article_id = st.article_id and co.site_id = st.site_id
            )
            select art.id, art.reference, art.designation, art.unite, art.famille, art.sous_famille, art.delai, art.type_article,
                   x.site_id, x.stock, x.conso, coalesce(tr.q, 0) as transit,
                   coalesce(pe.net, 0) as net, coalesce(pe.entrees, 0) as entrees, coalesce(pe.sorties, 0) as sorties
              from art
              left join x on x.article_id = art.id
              left join tr on tr.article_id = art.id
              left join pe on pe.article_id = art.id
             order by {$ordre}";

        $bindings = [
            ...$b,
            ...$bSites,                                             // st
            ...self::NATURES_CONSOMMATION, $debutConso, ...$bSites, // co : mouvements
            $debutConso, ...$bSites,                                // co : retours sur bons de sortie
            $debutConso, ...$bSites,                                // co : historique Excel
            ...$bSites,                                             // tr
            $depuis ?? '9999-12-31', ...$bSites,                    // pe (sans date : rien)
            ...(isset($f['rapport_id']) ? [$f['rapport_id']] : []),
        ];

        $parArticle = [];
        foreach (DB::select($sql, $bindings) as $r) {
            $a = $parArticle[$r->id] ??= [
                'article_id' => $r->id, 'reference' => $r->reference, 'designation' => $r->designation, 'unite' => $r->unite,
                'famille' => $r->famille, 'sous_famille' => $r->sous_famille, 'delai_appro' => (int) $r->delai,
                'type_article' => $r->type_article,
                'par_site' => [], 'conso_periode' => 0.0, 'transit' => (float) $r->transit,
                'net' => (float) $r->net, 'entrees' => (float) $r->entrees, 'sorties' => (float) $r->sorties,
            ];
            if ($r->site_id !== null) {
                $a['par_site'][$r->site_id] = round((float) $r->stock, 3);
                $a['conso_periode'] += (float) $r->conso;
            }
            $parArticle[$r->id] = $a;
        }

        $lignes = [];
        $n = 0;
        foreach ($parArticle as $a) {
            $stock = round(array_sum($a['par_site']), 3);
            $moyenne = $a['conso_periode'] / $mois;
            $parJour = $moyenne / 30;
            $delai = $a['delai_appro'];
            $jours = $parJour > 0 ? (int) floor($stock / $parJour) : null;
            // L'outillage se prête et revient : pas de besoin d'achat calculé sur des sorties
            $criticite = $a['type_article'] === 'OUTILLAGE' ? 'OUTILLAGE' : ($parJour <= 0 ? 'SANS_CONSOMMATION'
                : ($jours <= $delai ? 'URGENT' : ($jours <= $delai + $securite ? 'NECESSAIRE' : 'SATISFAISANT')));
            $ligne = [
                'n' => ++$n, 'article_id' => $a['article_id'], 'reference' => $a['reference'], 'designation' => $a['designation'],
                'unite' => $a['unite'], 'famille' => $a['famille'], 'sous_famille' => $a['sous_famille'],
                'par_site' => (object) $a['par_site'], 'stock' => $stock, 'transit' => $a['transit'],
                'stock_final' => round($stock + $a['transit'], 3),
                'consommation_moyenne' => round($moyenne, 2), 'delai_appro' => $delai, 'delai_securite' => $securite,
                'stock_minimum' => (int) ceil($parJour * $delai), 'stock_securite' => (int) ceil($parJour * $securite),
                'stock_alerte' => (int) ceil($parJour * ($delai + $securite)),
                'jours_restants' => $jours, 'criticite' => $criticite, 'libelle_criticite' => self::CRITICITES[$criticite],
            ];
            if ($depuis !== null) {
                // Stock au début de la période = stock final actuel − tout ce qui a bougé depuis ; « autres » = transferts
                // (hors transit), inventaires, ajustements et annulations, pour que SI + entrées − sorties + autres = stock final.
                $ligne['stock_initial'] = round($ligne['stock_final'] - $a['net'], 3);
                $ligne['entrees'] = round($a['entrees'], 3);
                $ligne['sorties'] = round($a['sorties'], 3);
                $ligne['autres'] = round($a['net'] - $a['entrees'] + $a['sorties'], 3);
            }
            $lignes[] = $ligne;
        }

        return $lignes;
    }
}
