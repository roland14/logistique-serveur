<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organisation des demandeurs (demande de la logistique) :
 *  - une direction a un ou plusieurs départements, un département peut avoir des services ;
 *  - chaque demandeur (agent qui demande du matériel) est rattaché à sa direction, son département ou service,
 *    et à la localité où il travaille ;
 *  - une demande de matériel garde le demandeur, son département et sa localité (en plus du texte d'origine).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('socle.directions', 'localite_id')) {
            Schema::table('socle.directions', function (Blueprint $t) {
                $t->uuid('localite_id')->nullable();           // siège de la direction
                $t->foreign('localite_id')->references('id')->on('socle.localites');
            });
        }

        Schema::create('socle.departements', function (Blueprint $t) {
            $t->cleUuid();
            $t->uuid('direction_id');
            $t->uuid('parent_id')->nullable();                 // rempli : c'est un service de ce département
            $t->string('code', 20)->unique();
            $t->string('nom', 150);
            $t->uuid('localite_id')->nullable();
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
            $t->foreign('direction_id')->references('id')->on('socle.directions');
            $t->foreign('localite_id')->references('id')->on('socle.localites');
            $t->index('direction_id');
        });
        // Lien d'un service vers son département : ajouté une fois la table créée avec sa clé primaire
        // (dans le même « create », PostgreSQL recevait la clé étrangère avant la clé primaire).
        Schema::table('socle.departements', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('socle.departements');
        });

        Schema::create('socle.demandeurs', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('matricule', 30)->nullable()->unique();
            $t->string('nom', 150);
            $t->string('fonction', 150)->nullable();
            $t->string('telephone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->uuid('direction_id');
            $t->uuid('departement_id')->nullable();
            $t->uuid('localite_id')->nullable();
            $t->uuid('utilisateur_id')->nullable()->unique();  // s'il a aussi un compte dans l'application
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
            $t->foreign('direction_id')->references('id')->on('socle.directions');
            $t->foreign('departement_id')->references('id')->on('socle.departements');
            $t->foreign('localite_id')->references('id')->on('socle.localites');
            $t->foreign('utilisateur_id')->references('id')->on('socle.utilisateurs');
            $t->index('direction_id');
            $t->index('departement_id');
        });

        Schema::table('demandes.demandes', function (Blueprint $t) {
            $t->uuid('demandeur_id')->nullable();
            $t->uuid('departement_id')->nullable();
            $t->uuid('localite_id')->nullable();
            $t->foreign('demandeur_id')->references('id')->on('socle.demandeurs');
            $t->foreign('departement_id')->references('id')->on('socle.departements');
            $t->foreign('localite_id')->references('id')->on('socle.localites');
            $t->index('demandeur_id');
        });
    }

    public function down(): void
    {
        Schema::table('demandes.demandes', function (Blueprint $t) {
            $t->dropForeign(['demandeur_id']);
            $t->dropForeign(['departement_id']);
            $t->dropForeign(['localite_id']);
            $t->dropColumn(['demandeur_id', 'departement_id', 'localite_id']);
        });
        Schema::dropIfExists('socle.demandeurs');
        Schema::dropIfExists('socle.departements');
        Schema::table('socle.directions', function (Blueprint $t) {
            $t->dropForeign(['localite_id']);
            $t->dropColumn('localite_id');
        });
    }
};
