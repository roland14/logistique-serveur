<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Socle : sites, directions, utilisateurs, rôles et permissions, affectations (rôle + sites),
 * sessions de connexion et journal d'audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('socle.sites', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 20)->unique();
            $t->string('nom', 120);
            $t->string('type_site', 20)->default('MAGASIN');          // MAGASIN | ENTREPOT | DEPOT
            $t->string('localite', 80)->nullable();
            $t->string('adresse', 250)->nullable();
            $t->string('telephone', 40)->nullable();
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });

        Schema::create('socle.directions', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 20)->unique();
            $t->string('nom', 150);
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });

        Schema::create('socle.utilisateurs', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('identifiant', 60)->unique();                 // toujours en minuscules
            $t->string('email', 160)->nullable()->unique();
            $t->string('nom_complet', 150);
            $t->string('telephone', 40)->nullable();
            $t->string('fonction', 120)->nullable();
            $t->string('mot_de_passe', 255);
            $t->boolean('actif')->default(true);
            $t->boolean('doit_changer_mdp')->default(true);
            $t->integer('echecs_connexion')->default(0);
            $t->timestampTz('verrouille_jusqu')->nullable();
            $t->timestampTz('derniere_connexion')->nullable();
            $t->colonnesSuivi();
        });

        // Copie en base des permissions déclarées par les modules (commande socle:permissions).
        Schema::create('socle.permissions', function (Blueprint $t) {
            $t->string('code', 80)->primary();
            $t->string('module', 60);
            $t->string('libelle', 200);
            $t->boolean('par_site')->default(true);
        });

        Schema::create('socle.roles', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 40)->unique();
            $t->string('nom', 100);
            $t->text('description')->nullable();
            $t->boolean('systeme')->default(false);                   // rôle livré : non supprimable
            $t->colonnesSuivi();
        });

        Schema::create('socle.role_permissions', function (Blueprint $t) {
            $t->foreignUuid('role_id')->constrained('socle.roles')->cascadeOnDelete();
            $t->string('permission_code', 80);
            $t->foreign('permission_code')->references('code')->on('socle.permissions')->cascadeOnDelete();
            $t->primary(['role_id', 'permission_code']);
        });

        // Un rôle donné à un utilisateur, sur une liste de sites ou sur tous les sites, pour une période.
        // Une affectation retirée n'est jamais effacée : elle est close (date de fin).
        Schema::create('socle.affectations', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('utilisateur_id')->index()->constrained('socle.utilisateurs');
            $t->foreignUuid('role_id')->constrained('socle.roles');
            $t->boolean('tous_sites')->default(false);
            $t->date('date_debut')->default(DB::raw('current_date'));
            $t->date('date_fin')->nullable();
            $t->string('motif', 250)->nullable();
            $t->foreignUuid('attribuee_par')->nullable()->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });

        Schema::create('socle.affectation_sites', function (Blueprint $t) {
            $t->foreignUuid('affectation_id')->constrained('socle.affectations')->cascadeOnDelete();
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->primary(['affectation_id', 'site_id']);
        });

        // Sessions de connexion : jetons opaques, stockés sous forme d'empreinte (jamais en clair).
        Schema::create('socle.sessions_connexion', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('utilisateur_id')->index()->constrained('socle.utilisateurs');
            $t->string('empreinte_acces', 64)->unique();
            $t->timestampTz('acces_expire_le');
            $t->string('empreinte_renouvellement', 64)->unique();
            $t->timestampTz('renouvellement_expire_le');
            $t->timestampTz('revoquee_le')->nullable();
            $t->uuid('remplacee_par')->nullable();
            $t->string('adresse_ip', 60)->nullable();
            $t->string('appareil', 250)->nullable();
            $t->timestampTz('cree_le')->useCurrent();
        });

        // Journal d'audit : qui a fait quoi, quand, avant/après. Jamais modifié ni effacé.
        Schema::create('socle.journal_audit', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->timestampTz('horodatage')->useCurrent()->index();
            $t->foreignUuid('utilisateur_id')->nullable()->index()->constrained('socle.utilisateurs');
            $t->string('action', 60);
            $t->string('entite', 60);
            $t->string('entite_id', 60)->nullable();
            $t->jsonb('avant')->nullable();
            $t->jsonb('apres')->nullable();
            $t->string('adresse_ip', 60)->nullable();
            $t->string('requete_id', 64)->nullable();
            $t->index(['entite', 'entite_id']);
        });
    }

    public function down(): void
    {
        foreach (['journal_audit', 'sessions_connexion', 'affectation_sites', 'affectations', 'role_permissions', 'roles',
                  'permissions', 'utilisateurs', 'directions', 'sites'] as $table) {
            Schema::dropIfExists("socle.{$table}");
        }
    }
};
