<?php

namespace App\Modules\Systeme\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;

/**
 * GET /v1/systeme/taches/{tache} : lance une tâche planifiée par un appel HTTP.
 * Sur Vercel il n'y a pas de cron sur la machine : Vercel Cron appelle cette adresse avec « Authorization: Bearer CRON_SECRET ».
 * Seules les tâches de la liste peuvent être lancées ; sans secret configuré, l'adresse est fermée.
 */
class TachesController
{
    private const TACHES = [
        'alertes' => 'notifications:alertes',
        'courriels' => 'notifications:courriels',
        'purger' => 'notifications:purger',
    ];

    public function __invoke(Request $request, string $tache): JsonResponse
    {
        $secret = (string) config('socle.secret_taches');
        if ($secret === '' || ! hash_equals('Bearer '.$secret, (string) $request->header('Authorization'))) {
            throw ErreurMetier::nonAuthentifie('Accès refusé.', 'TACHE_NON_AUTORISEE');
        }
        $commande = self::TACHES[$tache] ?? throw ErreurMetier::introuvable('Tâche inconnue.');
        $debut = microtime(true);
        $code = Artisan::call($commande);

        return response()->json(['tache' => $tache, 'code' => $code, 'duree_ms' => (int) ((microtime(true) - $debut) * 1000),
            'sortie' => mb_substr(trim(Artisan::output()), 0, 2000)], $code === 0 ? 200 : 500);
    }
}
