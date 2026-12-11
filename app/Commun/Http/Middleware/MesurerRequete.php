<?php

namespace App\Commun\Http\Middleware;

use App\Modules\Socle\Securite\Memoire;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Mesure de chaque requête :
 *  - en-tête « Server-Timing » : temps total, temps passé en base et nombre de requêtes SQL
 *    (visible dans l'onglet Réseau du navigateur, rubrique « Timing ») ;
 *  - les requêtes lentes sont écrites dans storage/logs/laravel.log avec leurs requêtes SQL les plus longues.
 * Après une modification des comptes, rôles, affectations ou sessions, la mémoire des droits est oubliée.
 */
class MesurerRequete
{
    public function handle(Request $request, Closure $next): Response
    {
        $debut = microtime(true);
        $nombre = 0;
        $tempsBase = 0.0;
        $lentes = [];
        DB::listen(function (QueryExecuted $q) use (&$nombre, &$tempsBase, &$lentes) {
            $nombre++;
            $tempsBase += $q->time;
            if (count($lentes) < 50) {
                $lentes[] = [round($q->time), mb_substr($q->sql, 0, 300)];
            }
        });

        $reponse = $next($request);

        if (! $request->isMethodSafe() && $reponse->isSuccessful() && $request->is('v1/admin/*', 'v1/auth/*')) {
            Memoire::oublierTout();
        }

        $total = (microtime(true) - $debut) * 1000;
        // Détail des temps : utile en développement et pour « logistique:mesurer », caché en production
        if (config('socle.server_timing', config('app.debug')) || app()->runningInConsole()) {
            $reponse->headers->set('Server-Timing', sprintf('app;dur=%.0f;desc="Total", db;dur=%.0f;desc="Base (%d requêtes)"', $total, $tempsBase, $nombre));
        }
        if ($total >= (int) config('socle.requete_lente_ms', 1500)) {
            usort($lentes, fn ($a, $b) => $b[0] <=> $a[0]);
            Log::warning('Requête lente', ['methode' => $request->method(), 'adresse' => $request->path(), 'total_ms' => round($total),
                'base_ms' => round($tempsBase), 'requetes_sql' => $nombre, 'plus_longues' => array_slice($lentes, 0, 5)]);
        }

        return $reponse;
    }
}
