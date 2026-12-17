<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Rapports\Services\Rapports;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Models\Piece;
use Illuminate\Support\Facades\DB;

/**
 * Retour en stock de matériel sorti en consommation et pas utilisé (le câble qui reste après le chantier).
 * Le retour part du bon de sortie d'origine : on ne rend pas plus que ce qui est sorti (moins ce qui est déjà revenu),
 * et pour un article numéroté, les mêmes numéros de série. Il crée un bon d'entrée RETOUR_SORTIE relié à la sortie ;
 * la consommation des rapports et des analyses est nette de ces retours.
 */
class RetoursSortie
{
    public const ETATS = ['BON' => 'Bon état', 'DEFECTUEUX' => 'Défectueux'];

    public function __construct(private readonly Mouvements $mouvements) {}

    /** Ce qui peut encore revenir de ce bon de sortie, et les retours déjà faits. */
    public function retournable(Connecte $c, string $pieceId): array
    {
        $p = $this->piece($c, $pieceId, 'stock.consulter');
        $sorti = DB::table('stock.mouvements as m')->join('catalogue.articles as a', 'a.id', '=', 'm.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('m.piece_id', $p->id)->where('m.sens', -1)
            ->groupBy('m.article_id', 'a.reference', 'a.designation', 'a.mode_suivi', 'u.code', 'u.decimales')
            ->orderByRaw('min(m.ligne)')
            ->get(['m.article_id', 'a.reference', 'a.designation', 'a.mode_suivi', 'u.code as unite', 'u.decimales',
                DB::raw('sum(m.quantite) as sorti')]);
        $rendu = self::dejaRendu($p->id);
        $series = DB::table('stock.mouvements as m')->join('stock.mouvement_series as ms', 'ms.mouvement_id', '=', 'm.id')
            ->join('stock.series as s', 's.id', '=', 'ms.serie_id')
            ->where('m.piece_id', $p->id)->where('m.sens', -1)->where('s.statut', 'SORTI')
            ->orderBy('s.numero')->get(['m.article_id', 's.numero'])->groupBy('article_id');
        $lots = DB::table('stock.mouvements as m')->join('stock.lots as l', 'l.id', '=', 'm.lot_id')
            ->where('m.piece_id', $p->id)->where('m.sens', -1)->distinct()->orderBy('l.numero')
            ->get(['m.article_id', 'l.numero'])->groupBy('article_id');

        return [
            'piece_id' => $p->id, 'numero' => $p->numero, 'retournable' => $this->estRetournable($p),
            'lignes' => $sorti->map(fn ($l) => [
                'article_id' => $l->article_id, 'reference' => $l->reference, 'designation' => $l->designation,
                'mode_suivi' => $l->mode_suivi, 'unite' => $l->unite, 'decimales' => (int) $l->decimales,
                'sorti' => (float) $l->sorti, 'deja_rendu' => ($rendu[$l->article_id] ?? 0) / 1000,
                'reste' => max(0, Quantites::milliemes($l->sorti) - ($rendu[$l->article_id] ?? 0)) / 1000,
                'series' => ($series->get($l->article_id) ?? collect())->pluck('numero')->all(),
                'lots' => ($lots->get($l->article_id) ?? collect())->pluck('numero')->all(),
            ])->all(),
            'retours' => DB::table('stock.retours_sortie as r')->join('stock.pieces as x', 'x.id', '=', 'r.piece_retour_id')
                ->where('r.piece_sortie_id', $p->id)->orderBy('x.date_piece')->orderBy('x.numero')
                ->get(['x.id', 'x.numero', 'x.date_piece', 'x.statut'])
                ->map(fn ($x) => ['id' => $x->id, 'numero' => $x->numero, 'date' => substr($x->date_piece, 0, 10), 'statut' => $x->statut])->all(),
        ];
    }

    /**
     * $d : date_piece, commentaire, emplacement_id (matériel en bon état), lignes [{article_id, quantite, series[], lot, etat}].
     *
     * @return array{id: string, numero: string}
     */
    public function rendre(Connecte $c, string $pieceId, array $d): array
    {
        return DB::transaction(function () use ($c, $pieceId, $d) {
            $p = $this->piece($c, $pieceId, 'stock.entree.saisir', verrou: true);
            $this->estRetournable($p) || throw ErreurMetier::regle('RETOUR_IMPOSSIBLE', "{$p->numero} n'est pas une sortie en consommation "
                .'valide : rien ne peut revenir par ce chemin.');
            $sorti = DB::table('stock.mouvements')->where('piece_id', $p->id)->where('sens', -1)->groupBy('article_id')
                ->selectRaw('article_id, sum(quantite) as q')->pluck('q', 'article_id')->map(fn ($q) => Quantites::milliemes($q));
            $rendu = self::dejaRendu($p->id);
            $quarantaine = DB::table('stock.emplacements')->where('site_id', $p->site_id)->where('type_emplacement', 'QUARANTAINE')
                ->where('actif', true)->orderBy('code')->value('id');

            $parArticle = [];
            $lignes = [];
            foreach ($d['lignes'] as $l) {
                $articleId = strtolower($l['article_id']);
                $sorti->has($articleId) || throw ErreurMetier::regle('ARTICLE_HORS_BON', "Cet article ne fait pas partie de {$p->numero}.");
                [$article, $unite] = Mouvements::controlerArticle($articleId);
                $series = Suivi::numeros($l['series'] ?? null);
                $q = $series !== [] ? count($series) * 1000 : Quantites::controler($l['quantite'] ?? 0, $unite->decimales, $article->reference, $unite->code);
                $parArticle[$articleId] = ($parArticle[$articleId] ?? 0) + $q;
                $reste = $sorti[$articleId] - ($rendu[$articleId] ?? 0);
                if ($parArticle[$articleId] > $reste) {
                    throw ErreurMetier::regle('DEPASSE_RESTE', "{$article->reference} : il reste ".Quantites::texte($reste)
                        ." {$unite->code} sorti(s) par {$p->numero} et pas encore revenu(s).", ['reste' => $reste / 1000]);
                }
                if ($series !== []) {
                    $sortis = DB::table('stock.mouvements as m')->join('stock.mouvement_series as ms', 'ms.mouvement_id', '=', 'm.id')
                        ->join('stock.series as s', 's.id', '=', 'ms.serie_id')
                        ->where('m.piece_id', $p->id)->where('m.article_id', $articleId)->whereIn('s.numero', $series)->pluck('s.numero')->all();
                    $etrangers = array_diff($series, $sortis);
                    $etrangers === [] || throw ErreurMetier::regle('SERIE_HORS_BON', "{$article->reference} : n° "
                        .implode(', ', $etrangers)." pas sorti(s) par {$p->numero}.");
                }
                $etat = $l['etat'] ?? 'BON';
                $lignes[] = ['article_id' => $articleId, 'quantite' => Quantites::versBase($q), 'series' => $series, 'lot' => $l['lot'] ?? null,
                    'emplacement_id' => $etat === 'BON' ? ($d['emplacement_id'] ?? null) : ($quarantaine ?? ($d['emplacement_id'] ?? null))];
            }

            $be = $this->mouvements->saisirEntree($c, [
                'site_id' => $p->site_id, 'nature' => 'RETOUR_SORTIE', 'date_piece' => $d['date_piece'] ?? null,
                'demandeur' => $p->demandeur ?? $p->beneficiaire, 'direction_id' => $p->direction_id, 'projet' => $p->projet,
                'emploi_id' => $p->emploi_id, 'reference_externe' => $p->numero,
                'commentaire' => mb_substr("Retour de matériel sorti par {$p->numero}"
                    .(($x = Texte::nettoyer($d['commentaire'] ?? null)) ? " : {$x}" : ''), 0, 1000),
                'confirmer_doublon' => true,
                'lignes' => $lignes,
            ]);
            DB::table('stock.retours_sortie')->insert(['piece_retour_id' => $be->id, 'piece_sortie_id' => $p->id]);

            return ['id' => $be->id, 'numero' => $be->numero];
        });
    }

    /**
     * Sorties en consommation dont une partie peut encore revenir (6 derniers mois par défaut), pour l'écran « Retours en
     * stock » : on cherche par n° de bon, agent ou bénéficiaire, chantier, référence de demande ou article.
     * ?site_id=&recherche=&depuis=
     */
    public function sortiesRetournables(Connecte $c, array $f): array
    {
        $depuis = $f['depuis'] ?? \App\Commun\Dates::aujourdhui()->subMonths(6)->toDateString();
        $rendu = "(select coalesce(sum(m.quantite), 0) from stock.retours_sortie r
                     join stock.pieces x on x.id = r.piece_retour_id and x.statut = 'VALIDE'
                     join stock.mouvements m on m.piece_id = x.id and m.sens = 1 where r.piece_sortie_id = p.id)";
        $sorti = '(select coalesce(sum(m.quantite), 0) from stock.mouvements m where m.piece_id = p.id and m.sens = -1)';
        $q = DB::table('stock.pieces as p')->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->where('p.type_piece', 'BS')->where('p.statut', 'VALIDE')->whereIn('p.nature', Rapports::NATURES_CONSOMMATION)
            ->where('p.date_piece', '>=', $depuis)->whereRaw("{$sorti} > {$rendu}")
            ->select('p.id', 'p.numero', 'p.date_piece', 'p.site_id', 's.code as site_code', 'p.nature', 'p.demandeur', 'p.beneficiaire',
                'p.projet', 'p.reference_externe')
            ->selectRaw("(select string_agg(distinct a.reference, ', ') from stock.mouvements m join catalogue.articles a on a.id = m.article_id
                            where m.piece_id = p.id) as articles")
            ->selectRaw("{$sorti} as sorti, {$rendu} as rendu");
        $c->droits()->filtrerSites($q, 'stock.entree.saisir', 'p.site_id');
        if ($site = $f['site_id'] ?? null) {
            $q->where('p.site_id', $site);
        }
        if ($t = Texte::nettoyer($f['recherche'] ?? null)) {
            $motif = '%'.mb_strtolower($t).'%';
            $q->where(fn ($o) => $o->whereRaw('lower(p.numero) like ?', [$motif])
                ->orWhereRaw("lower(coalesce(p.demandeur, '')) like ?", [$motif])->orWhereRaw("lower(coalesce(p.beneficiaire, '')) like ?", [$motif])
                ->orWhereRaw("lower(coalesce(p.projet, '')) like ?", [$motif])->orWhereRaw("lower(coalesce(p.reference_externe, '')) like ?", [$motif])
                ->orWhereExists(fn ($x) => $x->from('stock.mouvements as m')->join('catalogue.articles as a', 'a.id', '=', 'm.article_id')
                    ->whereColumn('m.piece_id', 'p.id')
                    ->where(fn ($w) => $w->whereRaw('lower(a.reference) like ?', [$motif])->orWhereRaw('lower(a.designation) like ?', [$motif]))));
        }

        return $q->orderByDesc('p.date_piece')->orderByDesc('p.numero')->limit(50)->get()->map(fn ($p) => [
            'id' => $p->id, 'numero' => $p->numero, 'date_piece' => substr($p->date_piece, 0, 10), 'site_id' => $p->site_id,
            'site_code' => $p->site_code, 'libelle_nature' => Piece::libelleNature($p->nature), 'demandeur' => $p->demandeur,
            'beneficiaire' => $p->beneficiaire, 'projet' => $p->projet, 'reference_externe' => $p->reference_externe,
            'articles' => $p->articles, 'deja_rendu' => (float) $p->rendu > 0,
        ])->all();
    }

    /** Derniers retours en stock : matériel sorti puis rendu, et retours de prêts. ?site_id= */
    public function derniers(Connecte $c, array $f): array
    {
        $q = DB::table('stock.pieces as p')->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->leftJoin('stock.retours_sortie as r', 'r.piece_retour_id', '=', 'p.id')
            ->leftJoin('stock.pieces as o', 'o.id', '=', 'r.piece_sortie_id')
            ->leftJoin('prets.prets as pr', fn ($j) => $j->on('pr.numero', '=', 'p.reference_externe')->where('p.nature', '=', 'RETOUR_PRET'))
            ->where('p.type_piece', 'BE')->whereIn('p.nature', ['RETOUR_SORTIE', 'RETOUR_PRET'])
            ->select('p.id', 'p.numero', 'p.date_piece', 'p.statut', 'p.nature', 's.code as site_code', 'p.demandeur', 'p.commentaire',
                'o.id as sortie_id', 'o.numero as sortie', 'pr.id as pret_id', 'pr.numero as pret')
            ->selectRaw("(select string_agg(a.reference || ' × ' || rtrim(to_char(m.quantite, 'FM999999990.999'), '.'), ', ' order by m.ligne)
                            from stock.mouvements m join catalogue.articles a on a.id = m.article_id where m.piece_id = p.id) as materiel");
        $c->droits()->filtrerSites($q, 'stock.consulter', 'p.site_id');
        if ($site = $f['site_id'] ?? null) {
            $q->where('p.site_id', $site);
        }

        return $q->orderByDesc('p.date_piece')->orderByDesc('p.numero')->limit(30)->get()->map(fn ($p) => [
            'id' => $p->id, 'numero' => $p->numero, 'date' => substr($p->date_piece, 0, 10), 'statut' => $p->statut, 'nature' => $p->nature,
            'libelle_nature' => Piece::libelleNature($p->nature), 'site_code' => $p->site_code, 'agent' => $p->demandeur,
            'sortie_id' => $p->sortie_id, 'sortie' => $p->sortie, 'pret_id' => $p->pret_id, 'pret' => $p->pret, 'materiel' => $p->materiel,
        ])->all();
    }

    /** @return array<string, int> [article_id => millièmes déjà revenus par des retours valides] */
    private static function dejaRendu(string $pieceSortieId): array
    {
        return DB::table('stock.retours_sortie as r')->join('stock.pieces as x', 'x.id', '=', 'r.piece_retour_id')
            ->join('stock.mouvements as m', 'm.piece_id', '=', 'x.id')
            ->where('r.piece_sortie_id', $pieceSortieId)->where('x.statut', 'VALIDE')->where('m.sens', 1)
            ->groupBy('m.article_id')->selectRaw('m.article_id, sum(m.quantite) as q')->pluck('q', 'article_id')
            ->map(fn ($q) => Quantites::milliemes($q))->all();
    }

    private function estRetournable(Piece $p): bool
    {
        return $p->type_piece === 'BS' && $p->statut === 'VALIDE' && in_array($p->nature, Rapports::NATURES_CONSOMMATION, true);
    }

    private function piece(Connecte $c, string $pieceId, string $permission, bool $verrou = false): Piece
    {
        $q = Piece::whereKey($pieceId);
        $p = ($verrou ? $q->lockForUpdate() : $q)->first() ?? throw ErreurMetier::introuvable('Bon introuvable.');
        $droits = $c->droits();
        if (! $droits->aSurSite($permission, $p->site_id)) {
            $droits->aSurSite('stock.consulter', $p->site_id) || throw ErreurMetier::introuvable('Bon introuvable.');
            $droits->exigerSite($permission, $p->site_id);
        }

        return $p;
    }
}
