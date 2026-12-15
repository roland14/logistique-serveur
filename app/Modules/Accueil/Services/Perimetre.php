<?php

namespace App\Modules\Accueil\Services;

use App\Modules\Socle\Securite\Droits;
use Illuminate\Database\Query\Builder;

/** Limite une requête aux sites où la personne a la permission, et au site choisi à l'écran s'il y en a un. */
final class Perimetre
{
    public static function limiter(Builder $q, Droits $droits, string $permission, string $colonne, ?string $siteId): Builder
    {
        $droits->filtrerSites($q, $permission, $colonne);
        if ($siteId !== null) {
            $q->where($colonne, $siteId);
        }

        return $q;
    }

    /** Même chose quand l'élément est visible depuis deux sites (transfert : départ ou arrivée). */
    public static function limiterDeux(Builder $q, Droits $droits, string $permission, string $col1, string $col2, ?string $siteId): Builder
    {
        $sites = $droits->sites($permission);
        if ($sites !== Droits::TOUS) {
            $sites === [] ? $q->whereRaw('false') : $q->where(fn ($w) => $w->whereIn($col1, $sites)->orWhereIn($col2, $sites));
        }
        if ($siteId !== null) {
            $q->where(fn ($w) => $w->where($col1, $siteId)->orWhere($col2, $siteId));
        }

        return $q;
    }
}
