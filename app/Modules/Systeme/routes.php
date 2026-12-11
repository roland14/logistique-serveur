<?php

use App\Modules\Systeme\Http\Controllers\TachesController;
use Illuminate\Support\Facades\Route;

// Tâches planifiées appelées par Vercel Cron (protégées par CRON_SECRET, voir TachesController)
Route::get('systeme/taches/{tache}', TachesController::class)->where('tache', '[a-z]+');
