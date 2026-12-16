<?php

namespace App\Modules\Prets\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Où est un outil : combien en magasin, en quarantaine (à réviser, en panne), chez quels agents, perdus ; pour un article
 * numéroté, l'état de chaque appareil ; et les réservations à venir. Affiché sur la fiche de l'article.
 */
class DisponibiliteOutils
{
    public function article(Connecte $c, string $articleId): array
    {
        $droits = $c->droits();
        ($droits->a('stock.consulter') || $droits->a(Prets::PERMISSION_VOIR)) || throw ErreurMetier::interdit();
        $article = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('a.id', $articleId)->first(['a.id', 'a.reference', 'a.type_article', 'a.mode_suivi', 'u.code as unite'])
            ?? throw ErreurMetier::introuvable('Article introuvable.');
        $sites = self::sites($c);
        $limiter = fn ($q, string $col) => $sites === '*' ? $q : $q->whereIn($col, $sites);
        $aujourdhui = Dates::aujourdhui()->toDateString();

        $stocks = $limiter(DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id'), 's.site_id')
            ->where('s.article_id', $article->id)->where('s.quantite', '>', 0)->groupBy('s.site_id')
            ->get(['s.site_id', DB::raw("sum(s.quantite) filter (where e.type_emplacement <> 'QUARANTAINE') as magasin"),
                DB::raw("sum(s.quantite) filter (where e.type_emplacement = 'QUARANTAINE') as quarantaine")])->keyBy('site_id');

        $chezAgents = $limiter(DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id'), 'p.site_id')
            ->leftJoin('stock.series as x', 'x.id', '=', 'l.serie_id')
            ->where('l.article_id', $article->id)->where('p.statut', 'EN_COURS')->whereRaw('l.quantite_rendue + l.quantite_perdue < l.quantite')
            ->orderBy('p.retour_prevu')->orderBy('p.numero')
            ->get(['p.id as pret_id', 'p.numero', 'p.site_id', 'p.type_pret', 'p.demandeur_id', 'p.agent', 'p.date_pret', 'p.retour_prevu',
                'x.numero as serie', DB::raw('l.quantite - l.quantite_rendue - l.quantite_perdue as reste')]);

        $perdus = (float) $limiter(DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id'), 'p.site_id')
            ->where('l.article_id', $article->id)->sum('l.quantite_perdue');

        $codes = DB::table('socle.sites')->pluck('code', 'id');
        $parSite = [];
        foreach ($stocks as $siteId => $s) {
            $parSite[$siteId] = ['site_id' => $siteId, 'site_code' => $codes[$siteId] ?? '?', 'magasin' => (float) $s->magasin,
                'quarantaine' => (float) $s->quarantaine, 'chez_agents' => 0.0];
        }
        foreach ($chezAgents as $l) {
            $parSite[$l->site_id] ??= ['site_id' => $l->site_id, 'site_code' => $codes[$l->site_id] ?? '?', 'magasin' => 0.0,
                'quarantaine' => 0.0, 'chez_agents' => 0.0];
            $parSite[$l->site_id]['chez_agents'] += (float) $l->reste;
        }

        $series = [];
        if ($article->mode_suivi === 'SERIE') {
            $prets = $chezAgents->filter(fn ($l) => $l->serie !== null)->keyBy('serie');
            $q = DB::table('stock.series as x')->leftJoin('stock.emplacements as e', 'e.id', '=', 'x.emplacement_id')
                ->where('x.article_id', $article->id)->whereIn('x.statut', ['EN_STOCK', 'SORTI', 'PERDU']);
            if ($sites !== '*') {
                $q->where(fn ($o) => $o->whereIn('x.site_id', $sites)->orWhereIn('x.numero', $prets->keys()->all()));
            }
            foreach ($q->orderBy('x.numero')->limit(200)->get(['x.numero', 'x.statut', 'x.site_id', 'e.code as emplacement', 'e.type_emplacement']) as $x) {
                $pret = $prets->get($x->numero);
                if ($x->statut === 'SORTI' && ! $pret) {
                    continue;                                   // sorti pour de bon (posé, consommé) : ce n'est plus un outil du magasin
                }
                $etat = $pret ? 'CHEZ_AGENT' : ($x->statut === 'PERDU' ? 'PERDU' : ($x->type_emplacement === 'QUARANTAINE' ? 'QUARANTAINE' : 'DISPONIBLE'));
                $series[] = ['numero' => $x->numero, 'etat' => $etat, 'site_code' => $codes[$x->site_id ?? ''] ?? null, 'emplacement' => $x->emplacement,
                    'agent' => $pret?->agent, 'pret_id' => $pret?->pret_id, 'pret' => $pret?->numero,
                    'retour_prevu' => $pret?->retour_prevu ? substr($pret->retour_prevu, 0, 10) : null,
                    'en_retard' => $pret?->retour_prevu !== null && $pret && substr($pret->retour_prevu, 0, 10) < $aujourdhui];
            }
        }

        $reservations = $limiter(DB::table('prets.reservations as r'), 'r.site_id')->leftJoin('stock.series as x', 'x.id', '=', 'r.serie_id')
            ->where('r.article_id', $article->id)->where('r.statut', 'ACTIVE')->where('r.au', '>=', $aujourdhui)
            ->orderBy('r.du')->limit(30)->get(['r.id', 'r.site_id', 'r.agent', 'r.du', 'r.au', 'r.motif', 'r.quantite', 'x.numero as serie'])
            ->map(fn ($r) => ['id' => $r->id, 'site_code' => $codes[$r->site_id] ?? '?', 'agent' => $r->agent, 'du' => substr($r->du, 0, 10),
                'au' => substr($r->au, 0, 10), 'motif' => $r->motif, 'quantite' => (float) $r->quantite, 'serie' => $r->serie])->all();

        $depuis = Dates::aujourdhui()->subYear()->toDateString();
        $usage = $limiter(DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id'), 'p.site_id')
            ->where('l.article_id', $article->id)->where('p.statut', '<>', 'ANNULE')->where('p.date_pret', '>=', $depuis)
            ->selectRaw('count(distinct p.id) as prets, count(distinct p.demandeur_id) as agents')->first();
        $retours = $limiter(DB::table('prets.retour_lignes as rl')->join('prets.lignes as l', 'l.id', '=', 'rl.ligne_id')
            ->join('prets.prets as p', 'p.id', '=', 'l.pret_id'), 'p.site_id')
            ->where('l.article_id', $article->id)
            ->selectRaw("count(*) filter (where rl.etat in ('A_REVISER', 'EN_PANNE')) as abimes, count(*) as total")->first();

        $parSite = array_values($parSite);
        $total = fn (string $cle) => round(array_sum(array_column($parSite, $cle)), 3);

        return [
            'article_id' => $article->id, 'type_article' => $article->type_article, 'mode_suivi' => $article->mode_suivi, 'unite' => $article->unite,
            'totaux' => ['magasin' => $total('magasin'), 'quarantaine' => $total('quarantaine'), 'chez_agents' => $total('chez_agents'), 'perdus' => $perdus],
            'par_site' => $parSite,
            'chez_agents' => $chezAgents->map(fn ($l) => ['pret_id' => $l->pret_id, 'numero' => $l->numero, 'site_code' => $codes[$l->site_id] ?? '?',
                'type_pret' => $l->type_pret, 'demandeur_id' => $l->demandeur_id, 'agent' => $l->agent, 'date_pret' => substr($l->date_pret, 0, 10),
                'retour_prevu' => $l->retour_prevu ? substr($l->retour_prevu, 0, 10) : null,
                'en_retard' => $l->retour_prevu !== null && substr($l->retour_prevu, 0, 10) < $aujourdhui,
                'serie' => $l->serie, 'reste' => (float) $l->reste])->values()->all(),
            'series' => $series,
            'reservations' => $reservations,
            'usage_12_mois' => ['prets' => (int) $usage->prets, 'agents' => (int) $usage->agents, 'retours' => (int) $retours->total,
                'retours_abimes' => (int) $retours->abimes],
        ];
    }

    /** Sites visibles : ceux du stock ou des prêts. @return list<string>|'*' */
    private static function sites(Connecte $c): array|string
    {
        $a = $c->droits()->sites('stock.consulter');
        $b = $c->droits()->sites(Prets::PERMISSION_VOIR);
        if ($a === '*' || $b === '*') {
            return '*';
        }

        return array_values(array_unique([...$a, ...$b]));
    }
}
