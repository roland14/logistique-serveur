<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rattachement au fournisseur :
 *  - chaque article a son fournisseur habituel (obligatoire à la création ; les articles déjà en base se complètent
 *    à l'écran ou par import « mise à jour ») ;
 *  - chaque pneu a son fournisseur ;
 *  - l'émetteur d'une carte carburant (TotalEnergies, SNPC, Puma…) est un fournisseur géré dans Achats → Fournisseurs.
 *    Les cartes existantes sont reliées au fournisseur du même nom quand il existe.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['catalogue.articles', 'parc.pneus', 'parc.cartes_carburant'] as $table) {
            if (! Schema::hasColumn($table, 'fournisseur_id')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->uuid('fournisseur_id')->nullable()->index();
                });
            }
        }
        // Clés étrangères ajoutées à part (une table à la fois, après les colonnes)
        Schema::table('catalogue.articles', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs'));
        Schema::table('parc.pneus', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs'));
        Schema::table('parc.cartes_carburant', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs'));

        DB::statement("update parc.cartes_carburant k set fournisseur_id = f.id
            from achats.fournisseurs f where k.fournisseur_id is null and lower(trim(f.nom)) = lower(trim(k.emetteur))");
    }

    public function down(): void
    {
        foreach (['catalogue.articles', 'parc.pneus', 'parc.cartes_carburant'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropForeign(['fournisseur_id']);
                $t->dropColumn('fournisseur_id');
            });
        }
    }
};
