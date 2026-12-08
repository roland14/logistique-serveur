<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // En développement et en test : toute erreur de modèle (attribut inconnu, chargement oublié) est signalée.
        Model::shouldBeStrict(! $this->app->isProduction());

        // Clé primaire UUID : permet de créer des enregistrements hors ligne sans conflit de numéros.
        Blueprint::macro('cleUuid', function () {
            /** @var Blueprint $this */
            return $this->uuid('id')->primary()->default(DB::raw('gen_random_uuid()'));
        });

        // Dates de création et de modification, avec fuseau horaire.
        Blueprint::macro('colonnesSuivi', function () {
            /** @var Blueprint $this */
            $this->timestampTz('cree_le')->useCurrent();
            $this->timestampTz('modifie_le')->useCurrent();
        });
    }
}
