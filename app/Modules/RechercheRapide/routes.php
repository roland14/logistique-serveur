<?php

use App\Modules\RechercheRapide\Http\Controllers\ChoixArticlesController;
use Illuminate\Support\Facades\Route;

/*
| Recherche « au fil de la frappe » des champs de saisie (chargé sous /v1).
| Une seule requête SQL par appel : la base est distante, chaque aller-retour compte.
*/
Route::middleware('connecte')->get('catalogue/articles/choix', ChoixArticlesController::class);
