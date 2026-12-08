<?php

namespace App\Modules\Notifications\Services;

use App\Commun\Dates;
use Illuminate\Support\Facades\DB;

/** Qui doit être prévenu : les utilisateurs actifs qui ont une permission sur un site (même règle que les droits). */
class Destinataires
{
    /** @return list<string> identifiants des utilisateurs */
    public static function avecPermission(string $permission, ?string $siteId = null): array
    {
        $parSite = DB::table('socle.permissions')->where('code', $permission)->value('par_site');
        if ($parSite === null) {
            return [];                                           // permission inconnue (module inactif)
        }
        $jour = Dates::aujourdhui()->toDateString();
        $q = DB::table('socle.affectations as a')
            ->join('socle.role_permissions as rp', fn ($j) => $j->on('rp.role_id', '=', 'a.role_id')->where('rp.permission_code', $permission))
            ->join('socle.utilisateurs as u', 'u.id', '=', 'a.utilisateur_id')
            ->where('u.actif', true)
            ->where('a.date_debut', '<=', $jour)
            ->where(fn ($w) => $w->whereNull('a.date_fin')->orWhere('a.date_fin', '>=', $jour));
        if ($parSite && $siteId !== null) {
            $q->where(fn ($w) => $w->where('a.tous_sites', true)->orWhereExists(fn ($e) => $e->selectRaw('1')
                ->from('socle.affectation_sites as s')->whereColumn('s.affectation_id', 'a.id')->where('s.site_id', $siteId)));
        }

        return $q->distinct()->pluck('a.utilisateur_id')->all();
    }
}
