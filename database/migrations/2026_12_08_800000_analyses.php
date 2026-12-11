<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module d'analyse M10 (projet Python séparé, « logistique-analyse ») : chaque nuit, il lit les données des modules
 * (sans jamais les modifier) et dépose ses résultats ici, dans le schéma « analyses ». L'API Laravel les sert ensuite
 * avec les droits habituels (site par site). Chaque table est une photo du dernier calcul : elle est remplacée à chaque passage.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create schema if not exists analyses');

        // Journal des passages du programme d'analyse
        Schema::create('analyses.executions', function (Blueprint $t) {
            $t->cleUuid();
            $t->timestampTz('debut')->useCurrent();
            $t->timestampTz('fin')->nullable();
            $t->string('statut', 10)->default('EN_COURS');                     // EN_COURS | REUSSIE | ECHOUEE
            $t->string('version', 20)->nullable();
            $t->jsonb('bilan')->nullable();                                     // lignes produites par calcul, durées
            $t->text('erreur')->nullable();
        });

        Schema::create('analyses.consommations_mensuelles', function (Blueprint $t) {
            $t->uuid('site_id');
            $t->uuid('article_id');
            $t->date('mois');                                                   // premier jour du mois
            $t->decimal('quantite', 14, 3);
            $t->decimal('valeur', 20, 2)->default(0);
            $t->integer('nb_sorties')->default(0);
            $t->primary(['site_id', 'article_id', 'mois']);
        });

        Schema::create('analyses.previsions', function (Blueprint $t) {
            $t->uuid('site_id');
            $t->uuid('article_id');
            $t->date('mois');
            $t->decimal('quantite', 14, 3);
            $t->string('methode', 20);                                          // HOLT | CROSTON | MOYENNE
            $t->decimal('erreur_relative', 8, 3)->nullable();                   // erreur moyenne sur les 3 derniers mois connus
            $t->primary(['site_id', 'article_id', 'mois']);
        });

        Schema::create('analyses.classification', function (Blueprint $t) {
            $t->uuid('site_id');
            $t->uuid('article_id');
            $t->char('classe_abc', 1);                                          // A : 80 % de la valeur consommée, B : 15 %, C : 5 %
            $t->char('classe_xyz', 1);                                          // X : régulier, Y : variable, Z : irrégulier
            $t->decimal('valeur_12_mois', 20, 2);
            $t->decimal('quantite_12_mois', 14, 3);
            $t->decimal('part_cumulee', 6, 4);
            $t->decimal('coefficient_variation', 8, 3)->nullable();
            $t->smallInteger('mois_avec_sortie');
            $t->primary(['site_id', 'article_id']);
        });

        Schema::create('analyses.couverture', function (Blueprint $t) {
            $t->uuid('site_id');
            $t->uuid('article_id');
            $t->decimal('stock', 14, 3);
            $t->decimal('valeur_stock', 20, 2)->default(0);
            $t->decimal('consommation_jour', 14, 4)->default(0);               // moyenne des 90 derniers jours
            $t->integer('jours_couverture')->nullable();                       // null : aucune consommation
            $t->date('derniere_sortie')->nullable();
            $t->date('derniere_entree')->nullable();
            $t->boolean('dormant');                                             // en stock, aucune sortie depuis 180 jours
            $t->primary(['site_id', 'article_id']);
        });

        Schema::create('analyses.seuils_recommandes', function (Blueprint $t) {
            $t->uuid('site_id');
            $t->uuid('article_id');
            $t->decimal('minimum', 14, 3);
            $t->decimal('maximum', 14, 3);
            $t->decimal('stock_securite', 14, 3);
            $t->decimal('consommation_mois', 14, 3);
            $t->integer('delai_jours');
            $t->string('origine_delai', 12);                                    // MESURE | FOURNISSEUR | DEFAUT
            $t->decimal('minimum_actuel', 14, 3)->nullable();
            $t->decimal('maximum_actuel', 14, 3)->nullable();
            $t->primary(['site_id', 'article_id']);
        });

        Schema::create('analyses.couts_vehicules', function (Blueprint $t) {
            $t->uuid('vehicule_id');
            $t->date('mois');
            $t->decimal('carburant', 16, 2)->default(0);
            $t->decimal('litres', 12, 2)->default(0);
            $t->decimal('entretiens', 16, 2)->default(0);
            $t->decimal('sinistres', 16, 2)->default(0);                       // franchises restées à notre charge
            $t->integer('km')->default(0);
            $t->decimal('cout_km', 12, 2)->nullable();
            $t->decimal('consommation_l100', 8, 2)->nullable();
            $t->primary(['vehicule_id', 'mois']);
        });
    }

    public function down(): void
    {
        foreach (['couts_vehicules', 'seuils_recommandes', 'couverture', 'classification', 'previsions', 'consommations_mensuelles', 'executions'] as $t) {
            Schema::dropIfExists("analyses.{$t}");
        }
    }
};
