<?php

namespace App\Modules\Achats\Services;

use App\Modules\Stock\Services\Quantites;
use Illuminate\Support\Facades\DB;

/**
 * Bon d'entrée issu d'une commande : pour chaque article, la quantité commandée, ce qui avait déjà été reçu par les
 * bons d'entrée précédents (encore valides), ce que ce bon reçoit et ce qui reste à recevoir après lui.
 */
final class SuiviReception
{
    /**
     * @return null|array{commande_id: string, commande: string, solde: bool,
     *     lignes: list<array{article_id: string, commande: float, deja_recu: float, recu: float, reste: float}>}
     */
    public static function pourBon(string $pieceId): ?array
    {
        $miennes = DB::table('achats.receptions as r')
            ->join('achats.lignes as l', 'l.id', '=', 'r.ligne_id')
            ->join('achats.commandes as c', 'c.id', '=', 'l.commande_id')
            ->where('r.piece_id', $pieceId)
            ->get(['r.ligne_id', 'r.quantite', 'l.article_id', 'l.quantite as commande', 'l.ligne', 'c.id as commande_id', 'c.numero']);
        if ($miennes->isEmpty()) {
            return null;
        }
        // Reçu avant ce bon (numéros de bon d'entrée séquentiels par site et par année), par des bons encore valides :
        // un bon annulé remet sa quantité en reliquat
        $numero = DB::table('stock.pieces')->where('id', $pieceId)->value('numero');
        $deja = DB::table('achats.receptions as r')->join('stock.pieces as p', 'p.id', '=', 'r.piece_id')
            ->whereIn('r.ligne_id', $miennes->pluck('ligne_id')->unique()->all())
            ->where('p.statut', 'VALIDE')->where('r.piece_id', '<>', $pieceId)->where('p.numero', '<', $numero)
            ->groupBy('r.ligne_id')->select('r.ligne_id', DB::raw('sum(r.quantite) as q'))->pluck('q', 'ligne_id');

        $lignes = $miennes->groupBy('ligne_id')->map(function ($rs, $ligneId) use ($deja) {
            $r = $rs->first();
            $commande = Quantites::nombre($r->commande);
            $avant = Quantites::nombre($deja[$ligneId] ?? 0);
            $recu = round($rs->sum(fn ($x) => Quantites::nombre($x->quantite)), 3);

            return ['article_id' => $r->article_id, 'ligne' => (int) $r->ligne, 'commande' => $commande, 'deja_recu' => $avant,
                'recu' => $recu, 'reste' => max(0, round($commande - $avant - $recu, 3))];
        })->sortBy('ligne')->values();

        // Commande soldée par ce bon : plus rien à recevoir sur aucune de ses lignes (y compris celles absentes de ce bon)
        $c = $miennes->first();
        $resteAilleurs = DB::table('achats.lignes as l')->where('l.commande_id', $c->commande_id)
            ->whereNotIn('l.id', $miennes->pluck('ligne_id')->unique()->all())
            ->whereRaw("l.quantite > (select coalesce(sum(r.quantite), 0) from achats.receptions r
                join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE' where r.ligne_id = l.id)")->exists();

        return [
            'commande_id' => $c->commande_id,
            'commande' => $c->numero,
            'solde' => ! $resteAilleurs && $lignes->every(fn ($l) => $l['reste'] <= 0),
            'lignes' => $lignes->map(fn ($l) => collect($l)->except('ligne')->all())->all(),
        ];
    }
}
