<?php

namespace App\Commun;

use Illuminate\Support\Carbon;

/**
 * Dates « métier » (date d'un bon, d'un mouvement…) : toujours à l'heure du Congo.
 * Les horodatages techniques (cree_le, sessions…) restent en UTC dans la base ; seule la notion de « jour » compte ici :
 * à 00 h 30 à Brazzaville, on est déjà le lendemain alors qu'il est encore 23 h 30 en UTC.
 */
class Dates
{
    public const FUSEAU = 'Africa/Brazzaville';

    public static function aujourdhui(): Carbon
    {
        return Carbon::today(self::FUSEAU);
    }

    /** « 2026-12-07 » -> date à minuit, heure du Congo. */
    public static function jour(string $date): Carbon
    {
        return Carbon::parse($date, self::FUSEAU)->startOfDay();
    }
}
