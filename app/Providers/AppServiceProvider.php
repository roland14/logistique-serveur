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
        // Base distante (Supabase) : ouvrir une connexion coûte cher (réseau + chiffrement).
        // Une connexion persistante est réutilisée d'une requête à l'autre par le même processus PHP.
        // DB_PERSISTANT=false pour revenir au fonctionnement classique. Jamais pendant les tests.
        // Pooler Supabase en mode « transaction » (port 6543, conseillé en serverless) : pas de requêtes préparées côté serveur
        if (env('DB_EMULER_PREPARATIONS', false)) {
            $connexion = config('database.default');
            config(["database.connections.{$connexion}.options" => [\PDO::ATTR_EMULATE_PREPARES => true]
                + (array) config("database.connections.{$connexion}.options", [])]);
        }
        if (env('DB_PERSISTANT', true) && ! $this->app->runningUnitTests()) {
            $connexion = config('database.default');
            if (config("database.connections.{$connexion}.driver") === 'pgsql') {
                // « + » et non « ... » : les options PDO ont des clés numériques, qu'il faut garder telles quelles.
                config(["database.connections.{$connexion}.options" => [\PDO::ATTR_PERSISTENT => true]
                    + (array) config("database.connections.{$connexion}.options", [])]);
            }
        }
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
