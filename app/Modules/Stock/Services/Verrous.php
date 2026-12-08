<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use Illuminate\Support\Facades\DB;

/** Verrous sur les mouvements : période clôturée, zone en cours d'inventaire. */
class Verrous
{
    public static function derniereCloture(): ?string
    {
        $date = DB::table('stock.clotures')->max('date_cloture');

        return $date ? substr($date, 0, 10) : null;
    }

    /** Aucun mouvement ne peut être daté d'une période clôturée. */
    public static function verifierPeriode(string $jour): void
    {
        $cloture = self::derniereCloture();
        if ($cloture !== null && $jour <= $cloture) {
            throw ErreurMetier::regle('PERIODE_CLOTUREE', 'La période est clôturée jusqu\'au '.date('d/m/Y', strtotime($cloture))
                .' : aucun mouvement ne peut être daté de cette période.', ['cloture' => $cloture]);
        }
    }

    /**
     * Condition SQL « ce solde est dans une zone en cours d'inventaire », pour l'alias de stock.stocks donné.
     * Sert au prélèvement automatique, qui passe ainsi à côté des zones gelées au lieu d'échouer.
     */
    public static function sqlZoneGelee(string $alias): string
    {
        return "exists (select 1 from stock.inventaires i
                         where i.site_id = {$alias}.site_id and i.statut = 'EN_COURS'
                           and (i.emplacement_ids is null or jsonb_exists(i.emplacement_ids, {$alias}.emplacement_id::text))
                           and (i.article_ids is null or jsonb_exists(i.article_ids, {$alias}.article_id::text))
                           and (i.famille_id is null or i.famille_id in (
                                   select f.id from catalogue.articles a join catalogue.familles f on f.id = a.famille_id
                                    where a.id = {$alias}.article_id
                                   union
                                   select f.parent_id from catalogue.articles a join catalogue.familles f on f.id = a.famille_id
                                    where a.id = {$alias}.article_id)))";
    }

    /** Numéro de l'inventaire en cours dont le périmètre contient cet article à cet emplacement, s'il y en a un. */
    public static function inventaireCouvrant(string $siteId, string $articleId, string $emplacementId): ?string
    {
        return DB::selectOne(
            "select i.numero
               from stock.inventaires i
              where i.site_id = ? and i.statut = 'EN_COURS'
                and (i.emplacement_ids is null or jsonb_exists(i.emplacement_ids, ?))
                and (i.article_ids is null or jsonb_exists(i.article_ids, ?))
                and (i.famille_id is null or i.famille_id in (
                        select f.id from catalogue.articles a join catalogue.familles f on f.id = a.famille_id where a.id = ?
                        union
                        select f.parent_id from catalogue.articles a join catalogue.familles f on f.id = a.famille_id where a.id = ?))
              limit 1",
            [$siteId, $emplacementId, $articleId, $articleId, $articleId])?->numero;
    }

    /** Pendant un inventaire, la zone comptée est gelée : aucun mouvement avant sa validation ou son annulation. */
    public static function verifierInventaire(string $siteId, string $articleId, string $emplacementId): void
    {
        if ($numero = self::inventaireCouvrant($siteId, $articleId, $emplacementId)) {
            $reference = DB::table('catalogue.articles')->where('id', $articleId)->value('reference');
            $emplacement = DB::table('stock.emplacements')->where('id', $emplacementId)->value('code');
            throw ErreurMetier::regle('INVENTAIRE_EN_COURS', "{$reference} à l'emplacement {$emplacement} est en cours d'inventaire "
                ."({$numero}) : aucun mouvement possible avant sa validation ou son annulation.", ['inventaire' => $numero]);
        }
    }
}
