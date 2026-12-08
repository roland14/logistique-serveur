<?php

namespace App\Modules\Stock\Services;

use Illuminate\Support\Facades\DB;

/**
 * Valorisation au coût unitaire moyen pondéré (CUMP), par site et par article.
 *
 *  - entrée : CUMP = (valeur en stock + quantité entrée × coût d'entrée) / (quantité en stock + quantité entrée) ;
 *    sans prix connu (retour de chantier, matériel trouvé, inventaire…), l'entrée se fait au CUMP du moment
 *    et ne le change donc pas ;
 *  - sortie : au CUMP du moment ; la dernière unité emporte exactement la valeur restante (pas de reste d'arrondi).
 * La ligne de coûts est verrouillée pendant le calcul : deux saisies simultanées ne faussent pas le CUMP.
 */
class Valorisation
{
    /**
     * Applique un mouvement et renvoie [coût unitaire, valeur] du mouvement.
     *
     * @return array{0: float, 1: float}
     */
    public static function appliquer(string $siteId, string $articleId, int $sens, int $q, ?float $coutEntree = null): array
    {
        $c = DB::selectOne(
            'insert into stock.couts (site_id, article_id, quantite, valeur) values (?, ?, 0, 0)
             on conflict (site_id, article_id) do update set quantite = stock.couts.quantite
             returning quantite, valeur', [$siteId, $articleId]);
        $stock = Quantites::milliemes($c->quantite);
        $valeur = (float) $c->valeur;
        $cump = $stock > 0 ? $valeur / ($stock / 1000) : 0.0;

        if ($sens > 0) {
            $cout = $coutEntree ?? $cump;
            $valeurMouvement = round($cout * $q / 1000, 4);
            $nouvelleQuantite = $stock + $q;
            $nouvelleValeur = $valeur + $valeurMouvement;
        } else {
            $valeurMouvement = $q >= $stock ? $valeur : round($valeur * $q / $stock, 4);
            $cout = $q > 0 ? $valeurMouvement / ($q / 1000) : $cump;
            $nouvelleQuantite = max(0, $stock - $q);
            $nouvelleValeur = $nouvelleQuantite === 0 ? 0.0 : max(0.0, $valeur - $valeurMouvement);
        }
        DB::update('update stock.couts set quantite = ?, valeur = ?, modifie_le = now() where site_id = ? and article_id = ?',
            [Quantites::versBase($nouvelleQuantite), number_format($nouvelleValeur, 4, '.', ''), $siteId, $articleId]);

        return [round($cout, 4), $valeurMouvement];
    }

    /** CUMP actuel d'un article sur un site (0 s'il n'y a rien en stock). */
    public static function cump(string $siteId, string $articleId): float
    {
        $c = DB::table('stock.couts')->where('site_id', $siteId)->where('article_id', $articleId)->first(['quantite', 'valeur']);

        return $c && (float) $c->quantite > 0 ? round((float) $c->valeur / (float) $c->quantite, 4) : 0.0;
    }

    /** Coût moyen des mouvements d'un bon pour un article (et un lot) : sert à valoriser la réception d'un transfert. */
    public static function coutDuBon(string $pieceId, string $articleId, ?string $lotId = null): ?float
    {
        $r = DB::table('stock.mouvements')->where('piece_id', $pieceId)->where('article_id', $articleId)
            ->when($lotId, fn ($q) => $q->where('lot_id', $lotId))
            ->selectRaw('sum(valeur) as valeur, sum(quantite) as quantite')->first();

        return $r && $r->valeur !== null && (float) $r->quantite > 0 ? round((float) $r->valeur / (float) $r->quantite, 4) : null;
    }
}
