<?php

use App\Modules\Organisation\Http\Controllers\OrganisationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Organisation : directions -> départements -> services, et demandeurs (agents) avec leur localité.
|--------------------------------------------------------------------------
*/

Route::pattern('departement', '[0-9a-fA-F-]{36}');
Route::pattern('demandeur', '[0-9a-fA-F-]{36}');
Route::pattern('direction_org', '[0-9a-fA-F-]{36}');

Route::middleware('connecte')->prefix('organisation')->group(function () {
    Route::get('arbre', [OrganisationController::class, 'arbre']);
    Route::get('departements', [OrganisationController::class, 'departements']);
    Route::get('demandeurs', [OrganisationController::class, 'demandeurs']);
    Route::get('demandeurs/{demandeur}', [OrganisationController::class, 'demandeur']);

    Route::middleware('permission:referentiels.directions.gerer')->group(function () {
        Route::patch('directions/{direction_org}', [OrganisationController::class, 'modifierDirection']);
        Route::post('departements', [OrganisationController::class, 'creerDepartement']);
        Route::patch('departements/{departement}', [OrganisationController::class, 'modifierDepartement']);
        Route::post('demandeurs', [OrganisationController::class, 'creerDemandeur']);
        Route::patch('demandeurs/{demandeur}', [OrganisationController::class, 'modifierDemandeur']);
    });
});
