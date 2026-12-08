<?php

namespace App\Modules\Stock\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Models\Piece;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** Traçabilité : où est chaque appareil (numéro de série), son historique, et le stock par lot avec péremption. */
class Tracabilite
{
    private const PERM = 'stock.consulter';

    private static function requeteSeries(): Builder
    {
        return DB::table('stock.series as x')
            ->join('catalogue.articles as a', 'a.id', '=', 'x.article_id')
            ->leftJoin('socle.sites as si', 'si.id', '=', 'x.site_id')
            ->leftJoin('stock.emplacements as e', 'e.id', '=', 'x.emplacement_id')
            ->leftJoin('stock.transferts as t', 't.id', '=', 'x.transfert_id')
            ->select('x.id', 'x.numero', 'x.article_id', 'a.reference', 'a.designation', 'x.statut', 'x.site_id',
                'si.code as site', 'e.code as emplacement', 't.numero as transfert', 'x.transfert_id');
    }

    public static function serie(object $x): array
    {
        return [
            'id' => $x->id, 'numero' => $x->numero, 'article_id' => $x->article_id, 'reference' => $x->reference,
            'designation' => $x->designation, 'statut' => $x->statut, 'libelle_statut' => Suivi::STATUTS[$x->statut],
            'site' => $x->site, 'emplacement' => $x->emplacement,
            'transfert' => in_array($x->statut, ['EN_TRANSIT', 'PERDU'], true) ? $x->transfert : null,
        ];
    }

    /** Appareils du périmètre (en stock, en route, ou déjà passés par un de mes sites). ?article_id=&site_id=&statut=&recherche= */
    public function series(Connecte $c, array $f): Builder
    {
        $q = self::requeteSeries();
        $sites = $c->droits()->sites(self::PERM);
        if ($sites !== '*') {
            // En stock sur un de mes sites, en route vers / depuis un de mes sites, ou passé par un de mes sites
            $q->where(fn ($w) => $w->whereIn('x.site_id', $sites)
                ->orWhereIn('t.site_depart_id', $sites)->orWhereIn('t.site_arrivee_id', $sites)
                ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('stock.mouvement_series as ms')
                    ->join('stock.mouvements as m', 'm.id', '=', 'ms.mouvement_id')
                    ->whereColumn('ms.serie_id', 'x.id')->whereIn('m.site_id', $sites)));
        }
        foreach (['article_id', 'site_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("x.{$champ}", $v);
            }
        }
        if (($r = Suivi::numero($f['recherche'] ?? '')) !== '') {
            $q->where('x.numero', 'like', '%'.addcslashes($r, '%_\\').'%');
        }

        return $q->orderBy('a.reference')->orderBy('x.numero');
    }

    /**
     * Tous les appareils portant ce numéro (un même numéro peut exister chez deux fabricants), avec leur historique.
     * Un appareil est visible si l'utilisateur consulte au moins un site par lequel il est passé.
     */
    public function tracer(Connecte $c, string $numero): array
    {
        $numero = Suivi::numero($numero);
        if ($numero === '') {
            throw ErreurMetier::regle('NUMERO_VIDE', 'Indiquez un numéro de série.');
        }
        $resultats = [];
        foreach (self::requeteSeries()->where('x.numero', $numero)->get() as $x) {
            $etapes = DB::table('stock.mouvement_series as ms')
                ->join('stock.mouvements as m', 'm.id', '=', 'ms.mouvement_id')
                ->join('stock.pieces as p', 'p.id', '=', 'm.piece_id')
                ->join('socle.sites as si', 'si.id', '=', 'm.site_id')
                ->join('stock.emplacements as e', 'e.id', '=', 'm.emplacement_id')
                ->where('ms.serie_id', $x->id)
                ->orderBy('m.date_mouvement')->orderBy('m.sequence')
                ->get(['m.date_mouvement', 'm.sens', 'm.site_id', 'p.id as piece_id', 'p.numero', 'p.type_piece', 'p.nature',
                       'p.fournisseur', 'p.beneficiaire', 'p.demandeur', 'si.code as site', 'e.code as emplacement']);
            $visibles = $etapes->filter(fn ($m) => $c->droits()->aSurSite(self::PERM, $m->site_id));
            if ($visibles->isEmpty()) {
                continue;
            }
            $resultats[] = [
                ...self::serie($x),
                'historique' => $visibles->map(fn ($m) => [
                    'date' => substr($m->date_mouvement, 0, 10), 'piece_id' => $m->piece_id, 'bon' => $m->numero,
                    'type_piece' => $m->type_piece, 'nature' => Piece::libelleNature($m->nature), 'site' => $m->site,
                    'emplacement' => $m->emplacement, 'sens' => (int) $m->sens,
                    'tiers' => $m->fournisseur ?? $m->beneficiaire ?? $m->demandeur,
                ])->values()->all(),
            ];
        }

        return $resultats;
    }

    /** Stock par lot et par site, du lot qui périme le plus tôt au plus tard. ?article_id=&site_id=&perimes_dans_jours= */
    public function lots(Connecte $c, array $f): array
    {
        $q = DB::table('stock.lots as l')
            ->join('stock.stocks as s', 's.lot_id', '=', 'l.id')
            ->join('socle.sites as si', 'si.id', '=', 's.site_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->groupBy('l.id', 'l.numero', 'l.date_peremption', 'a.id', 'a.reference', 'a.designation', 'si.id', 'si.code')
            ->havingRaw('sum(s.quantite) > 0')
            ->select('l.id', 'l.numero', 'l.date_peremption', 'a.id as article_id', 'a.reference', 'a.designation',
                'si.id as site_id', 'si.code as site', DB::raw('sum(s.quantite) as quantite'))
            ->orderByRaw('l.date_peremption nulls last')->orderBy('l.numero')->orderBy('si.code');
        $c->droits()->filtrerSites($q, self::PERM, 's.site_id');
        if ($v = $f['article_id'] ?? null) {
            $q->where('l.article_id', $v);
        }
        if ($v = $f['site_id'] ?? null) {
            $q->where('s.site_id', $v);
        }
        $aujourdhui = Dates::aujourdhui();
        if (isset($f['perimes_dans_jours'])) {
            $q->whereNotNull('l.date_peremption')
                ->where('l.date_peremption', '<=', $aujourdhui->copy()->addDays((int) $f['perimes_dans_jours'])->toDateString());
        }

        return $q->get()->map(fn ($r) => [
            'lot_id' => $r->id, 'numero' => $r->numero, 'article_id' => $r->article_id, 'reference' => $r->reference,
            'designation' => $r->designation, 'site_id' => $r->site_id, 'site' => $r->site,
            'date_peremption' => $r->date_peremption ? substr($r->date_peremption, 0, 10) : null,
            'jours_restants' => $r->date_peremption ? (int) $aujourdhui->diffInDays(Dates::jour(substr($r->date_peremption, 0, 10)), false) : null,
            'quantite' => Quantites::nombre($r->quantite),
        ])->all();
    }
}
