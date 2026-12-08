<?php

namespace App\Modules\Demandes\Services;

use App\Modules\Stock\Services\Quantites;
use Illuminate\Support\Facades\DB;

/**
 * Déclarée dans config/modules.php (« reservations ») : le reste à servir des demandes approuvées réserve le stock
 * du magasin. Servir, clôturer ou annuler une demande libère la réservation ; annuler un bon de sortie la reconstitue.
 */
class Reservations
{
    public static function quantite(string $siteId, string $articleId, ?string $exclureDemande = null): int
    {
        $reste = DB::table('demandes.lignes as l')
            ->join('demandes.demandes as d', 'd.id', '=', 'l.demande_id')
            ->where('d.statut', 'APPROUVEE')->where('d.site_id', $siteId)->where('l.article_id', $articleId)
            ->when($exclureDemande, fn ($q) => $q->where('d.id', '<>', $exclureDemande))
            ->selectRaw("coalesce(sum(greatest(l.quantite_approuvee - coalesce((
                    select sum(v.quantite) from demandes.livraisons v
                      join stock.pieces p on p.id = v.piece_id and p.statut = 'VALIDE'
                     where v.ligne_id = l.id), 0), 0)), 0) as reste")
            ->value('reste');

        return Quantites::milliemes($reste ?? 0);
    }
}
