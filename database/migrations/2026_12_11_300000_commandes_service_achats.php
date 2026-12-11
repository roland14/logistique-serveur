<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bons de commande passés par le service achats hors de l'application : la responsable logistique les enregistre
 * (déjà validés) avec le numéro du bon chez les achats.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('achats.commandes', 'externe')) {
            Schema::table('achats.commandes', function (Blueprint $t) {
                $t->boolean('externe')->default(false);
                $t->string('numero_achats', 60)->nullable();
                $t->index(['fournisseur_id', 'numero_achats']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('achats.commandes', function (Blueprint $t) {
            $t->dropIndex(['fournisseur_id', 'numero_achats']);
            $t->dropColumn(['externe', 'numero_achats']);
        });
    }
};
