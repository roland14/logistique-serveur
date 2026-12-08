<?php

namespace App\Modules\Achats\Services;

use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Quantites;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Support\Facades\DB;

/**
 * Déclarée dans config/modules.php (« approvisionnements ») : ce qui reste à recevoir des bons de commande validés
 * compte comme « en commande » dans le calcul des seuils. Fournit aussi les suggestions de commande.
 */
class Approvisionnement
{
    public static function enCommande(string $siteId, string $articleId): int
    {
        $reste = DB::table('achats.lignes as l')->join('achats.commandes as c', 'c.id', '=', 'l.commande_id')
            ->where('c.statut', 'VALIDEE')->where('c.site_id', $siteId)->where('l.article_id', $articleId)
            ->selectRaw("coalesce(sum(greatest(l.quantite - coalesce((
                    select sum(r.quantite) from achats.receptions r
                      join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE'
                     where r.ligne_id = l.id), 0), 0)), 0) as reste")
            ->value('reste');

        return Quantites::milliemes($reste ?? 0);
    }

    /**
     * Suggestions de commande pour un site : articles sous leur minimum, quantité pour revenir au maximum,
     * dernier fournisseur et dernier prix connus (pour préparer le bon de commande).
     */
    public function suggestions(Connecte $c, string $siteId): array
    {
        $c->droits()->exigerSite('achats.commandes.saisir', strtolower($siteId));

        return array_values(array_map(function ($l) use ($siteId) {
            $dernier = DB::table('achats.lignes as l')->join('achats.commandes as c', 'c.id', '=', 'l.commande_id')
                ->join('achats.fournisseurs as f', 'f.id', '=', 'c.fournisseur_id')
                ->where('l.article_id', $l['article_id'])->whereIn('c.statut', ['VALIDEE', 'CLOTUREE'])
                ->orderByRaw('case when c.site_id = ? then 0 else 1 end', [$siteId])->orderByDesc('c.date_commande')
                ->first(['f.id', 'f.nom', 'l.prix_unitaire', 'c.devise']);

            return [...$l, 'fournisseur_id' => $dernier?->id, 'fournisseur' => $dernier?->nom,
                'dernier_prix' => $dernier ? (float) $dernier->prix_unitaire : null, 'devise' => $dernier?->devise];
        }, array_filter(Seuils::etat(strtolower($siteId)), fn ($l) => $l['a_commander'] && $l['quantite_suggeree'] > 0)));
    }
}
