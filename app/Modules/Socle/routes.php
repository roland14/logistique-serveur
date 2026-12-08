<?php

use App\Modules\Socle\Http\Controllers\AffectationsController;
use App\Modules\Socle\Http\Controllers\AuthController;
use App\Modules\Socle\Http\Controllers\DirectionsController;
use App\Modules\Socle\Http\Controllers\JournalController;
use App\Modules\Socle\Http\Controllers\MoiController;
use App\Modules\Socle\Http\Controllers\RolesController;
use App\Modules\Socle\Http\Controllers\SitesController;
use App\Modules\Socle\Http\Controllers\UtilisateursController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Module Socle : connexion, administration des comptes et des droits, référentiels
|--------------------------------------------------------------------------
| Ces routes sont chargées automatiquement sous /v1 (voir routes/api.php).
*/

// Les identifiants dans les adresses sont toujours des UUID.
Route::pattern('utilisateur', '[0-9a-fA-F-]{36}');
Route::pattern('affectation', '[0-9a-fA-F-]{36}');
Route::pattern('role', '[0-9a-fA-F-]{36}');
Route::pattern('site', '[0-9a-fA-F-]{36}');
Route::pattern('direction', '[0-9a-fA-F-]{36}');

// ---------------------------------------------------------------- Connexion
Route::prefix('auth')->group(function () {
    Route::post('connexion', [AuthController::class, 'connexion']);
    Route::post('renouveler', [AuthController::class, 'renouveler']);
    Route::post('deconnexion', [AuthController::class, 'deconnexion']);

    // Accessibles avec un mot de passe provisoire
    Route::middleware('connecte:provisoire')->group(function () {
        Route::post('mot-de-passe', [AuthController::class, 'motDePasse']);
        Route::post('deconnexion-partout', [AuthController::class, 'deconnexionPartout']);
    });
});

Route::get('moi', MoiController::class)->middleware('connecte:provisoire');

Route::middleware('connecte')->group(function () {

    // ------------------------------------------------------------ Administration
    Route::prefix('admin')->group(function () {
        Route::middleware('permission:admin.utilisateurs.gerer')->group(function () {
            Route::get('utilisateurs', [UtilisateursController::class, 'index']);
            Route::post('utilisateurs', [UtilisateursController::class, 'store']);
            Route::get('utilisateurs/{utilisateur}', [UtilisateursController::class, 'show']);
            Route::patch('utilisateurs/{utilisateur}', [UtilisateursController::class, 'update']);
            Route::post('utilisateurs/{utilisateur}/reinitialiser-mot-de-passe', [UtilisateursController::class, 'reinitialiser']);
            Route::post('utilisateurs/{utilisateur}/debloquer', [UtilisateursController::class, 'debloquer']);
        });

        Route::middleware('permission:admin.affectations.gerer')->group(function () {
            Route::get('utilisateurs/{utilisateur}/affectations', [AffectationsController::class, 'index']);
            Route::post('utilisateurs/{utilisateur}/affectations', [AffectationsController::class, 'store']);
            Route::patch('affectations/{affectation}', [AffectationsController::class, 'update']);
            Route::delete('affectations/{affectation}', [AffectationsController::class, 'destroy']);
        });

        Route::get('roles', [RolesController::class, 'index']);         // droits vérifiés dans le contrôleur
        Route::middleware('permission:admin.roles.gerer')->group(function () {
            Route::get('permissions', [RolesController::class, 'permissions']);
            Route::post('roles', [RolesController::class, 'store']);
            Route::patch('roles/{role}', [RolesController::class, 'update']);
            Route::delete('roles/{role}', [RolesController::class, 'destroy']);
        });

        Route::get('journal', JournalController::class)->middleware('permission:admin.journal.consulter');
    });

    // ------------------------------------------------------------ Référentiels
    Route::get('sites', [SitesController::class, 'index']);
    Route::get('sites/{site}', [SitesController::class, 'show']);
    Route::middleware('permission:referentiels.sites.gerer')->group(function () {
        Route::post('sites', [SitesController::class, 'store']);
        Route::patch('sites/{site}', [SitesController::class, 'update']);
    });

    Route::get('directions', [DirectionsController::class, 'index']);
    Route::middleware('permission:referentiels.directions.gerer')->group(function () {
        Route::post('directions', [DirectionsController::class, 'store']);
        Route::patch('directions/{direction}', [DirectionsController::class, 'update']);
    });
});
