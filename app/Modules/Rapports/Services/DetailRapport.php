<?php

namespace App\Modules\Rapports\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Le détail d'une case de la synthèse nationale (clic sur une case) : les bons et lignes d'historique qui font le total,
 * avec exactement les mêmes règles que le calcul (Rapports) :
 *  - entrees : bons d'entrée (BE) valides depuis la date ;
 *  - sorties : bons de sortie (BS) valides depuis la date ;
 *  - autres : tous les autres mouvements depuis la date (transferts, inventaires, ajustements, annulations, bons annulés) ;
 *  - consommation : sorties de consommation des N derniers mois + consommation reprise du journal Excel ;
 *  - stock : le stock d'un site par emplacement (hors quarantaine) et ses derniers mouvements.
 * Seulement sur les sites où l'utilisateur consulte le stock.
 */
class DetailRapport
{
    private const MAX_LIGNES = 500;

    public function detail(Connecte $c, string $articleId, string $quoi, ?string $siteId, ?string $depuis): array
    {
        $sites = $c->droits()->sites('stock.consulter');
        $sites = $sites === '*' ? null : array_values((array) $sites);
        if ($siteId !== null) {
            if ($sites !== null && ! in_array($siteId, $sites, true)) {
                throw ErreurMetier::introuvable('Site introuvable.');
            }
            $sites = [$siteId];
        }
        $article = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('a.id', $articleId)->first(['a.id', 'a.reference', 'a.designation', 'u.code as unite'])
            ?? throw ErreurMetier::introuvable('Article introuvable.');
        $mois = max(1, (int) config('rapports.mois_consommation', 6));
        $depuis ??= Dates::aujourdhui()->startOfYear()->toDateString();
        $debutConso = Dates::aujourdhui()->subMonths($mois)->toDateString();

        $resultat = ['article' => (array) $article, 'quoi' => $quoi, 'site_id' => $siteId,
            'depuis' => $quoi === 'consommation' ? $debutConso : $depuis];

        if ($quoi === 'stock') {
            $siteId ?? throw ErreurMetier::regle('SITE_OBLIGATOIRE', 'Choisissez un site.');

            return [...$resultat,
                'emplacements' => DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
                    ->where('s.article_id', $articleId)->where('s.site_id', $siteId)->where('s.quantite', '<>', 0)
                    ->orderBy('e.ordre_prelevement')->orderBy('e.code')
                    ->get(['e.code', 'e.libelle', 'e.type_emplacement', 's.quantite'])
                    ->map(fn ($e) => [...(array) $e, 'quantite' => (float) $e->quantite])->all(),
                'lignes' => $this->mouvements($articleId, $sites, null, fn ($q) => $q, 15),
                'total_lignes' => null,
            ];
        }

        $natures = Rapports::NATURES_CONSOMMATION;
        $filtre = match ($quoi) {
            'entrees' => fn ($q) => $q->where('p.type_piece', 'BE')->where('p.statut', 'VALIDE')->where('m.sens', 1),
            'sorties' => fn ($q) => $q->where('p.type_piece', 'BS')->where('p.statut', 'VALIDE')->where('m.sens', -1),
            'autres' => fn ($q) => $q->where(fn ($o) => $o->whereNotIn('p.type_piece', ['BE', 'BS'])->orWhere('p.statut', '<>', 'VALIDE')
                ->orWhere(fn ($x) => $x->where('p.type_piece', 'BE')->where('m.sens', '<>', 1))
                ->orWhere(fn ($x) => $x->where('p.type_piece', 'BS')->where('m.sens', '<>', -1))),
            // Sorties en consommation, moins le matériel rendu ensuite (retours sur bon de sortie)
            'consommation' => fn ($q) => $q->where('p.statut', 'VALIDE')->where(fn ($o) => $o
                ->where(fn ($x) => $x->where('p.type_piece', 'BS')->where('m.sens', -1)->whereIn('p.nature', $natures))
                ->orWhere(fn ($x) => $x->where('p.type_piece', 'BE')->where('m.sens', 1)->where('p.nature', 'RETOUR_SORTIE'))),
            default => throw ErreurMetier::regle('DETAIL_INCONNU', 'Détail demandé inconnu.'),
        };
        $lignes = $this->mouvements($articleId, $sites, $resultat['depuis'], $filtre, self::MAX_LIGNES);
        if ($quoi === 'consommation') {
            $h = DB::table('stock.historique_excel as h')->join('socle.sites as s', 's.id', '=', 'h.site_id')
                ->where('h.article_id', $articleId)->where('h.consommation', true)->where('h.date_mouvement', '>=', $debutConso)
                ->when($sites !== null, fn ($q) => $q->whereIn('h.site_id', $sites))
                ->orderByDesc('h.date_mouvement')->limit(self::MAX_LIGNES)
                ->get(['h.date_mouvement', 'h.quantite', 'h.document', 'h.demandeur', 'h.beneficiaire', 'h.emploi_libelle', 's.code as site_code']);
            foreach ($h as $l) {
                $lignes[] = ['source' => 'historique', 'date' => $l->date_mouvement, 'site_code' => $l->site_code, 'quantite' => -(float) $l->quantite,
                    'bon' => $l->document, 'piece_id' => null, 'type_piece' => null, 'nature' => $l->emploi_libelle, 'statut' => null,
                    'tiers' => $l->demandeur ?: $l->beneficiaire, 'emplacement' => null];
            }
            usort($lignes, fn ($a, $b) => strcmp($b['date'], $a['date']));
            $lignes = array_slice($lignes, 0, self::MAX_LIGNES);
        }
        $total = $quoi === 'consommation'
            ? abs(array_sum(array_map(fn ($l) => $l['quantite'], $lignes)))     // net des retours
            : array_sum(array_map(fn ($l) => abs($l['quantite']), $lignes));

        return [...$resultat, 'lignes' => $lignes, 'total' => $total, 'tronque' => count($lignes) >= self::MAX_LIGNES,
            'mois_consommation' => $mois];
    }

    private function mouvements(string $articleId, ?array $sites, ?string $depuis, callable $filtre, int $max): array
    {
        $q = DB::table('stock.mouvements as m')->join('stock.pieces as p', 'p.id', '=', 'm.piece_id')
            ->join('socle.sites as s', 's.id', '=', 'm.site_id')
            ->leftJoin('stock.emplacements as e', 'e.id', '=', 'm.emplacement_id')
            ->where('m.article_id', $articleId)
            ->when($depuis !== null, fn ($q) => $q->where('m.date_mouvement', '>=', $depuis))
            ->when($sites !== null, fn ($q) => $q->whereIn('m.site_id', $sites));
        $filtre($q);

        return $q->orderByDesc('m.date_mouvement')->orderByDesc('p.numero')->limit($max)
            ->get(['m.date_mouvement', 'm.sens', 'm.quantite', 'p.id as piece_id', 'p.numero', 'p.type_piece', 'p.nature', 'p.statut',
                'p.fournisseur', 'p.demandeur', 'p.beneficiaire', 's.code as site_code', 'e.code as emplacement'])
            ->map(fn ($m) => ['source' => 'bon', 'date' => $m->date_mouvement, 'site_code' => $m->site_code,
                'quantite' => (float) $m->quantite * (int) $m->sens, 'bon' => $m->numero, 'piece_id' => $m->piece_id,
                'type_piece' => $m->type_piece, 'nature' => $m->nature, 'statut' => $m->statut,
                'tiers' => $m->fournisseur ?: ($m->demandeur ?: $m->beneficiaire), 'emplacement' => $m->emplacement])->all();
    }
}
