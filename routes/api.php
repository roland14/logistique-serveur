<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Routes de l'API Gestion de stock et logistique
|--------------------------------------------------------------------------
| Ce fichier ne contient que la santé et le chargement des modules.
| Les routes métier sont dans app/Modules/<Module>/routes.php,
| chargées automatiquement sous /v1.
*/

// Santé : le serveur répond et la base est joignable.
Route::get('/sante', function () {
    try {
        DB::select('select 1');
        $base = 'ok';
    } catch (Throwable) {
        $base = 'injoignable';
    }

    return response()->json([
        'statut' => 'ok',
        'application' => config('app.name'),
        'version' => config('app.version'),
        'environnement' => app()->environment(),
        'base' => $base,
        'heure' => now()->toIso8601String(),
    ]);
});

// Toutes les routes métier sont sous /v1.
// Chaque module déclare ses routes dans son propre fichier routes.php.
Route::prefix('v1')->group(function () {
    foreach (glob(app_path('Modules/*/routes.php')) as $fichier) {
        require $fichier;
    }
});
