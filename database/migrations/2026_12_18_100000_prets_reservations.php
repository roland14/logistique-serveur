<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Réservation d'outils : la soudeuse retenue pour une intervention prévue (du … au …), pour qu'elle ne soit pas prêtée à
 * quelqu'un d'autre entre-temps. Une réservation porte sur un appareil précis (numéro de série) ou sur une quantité
 * d'un article ; elle est « honorée » quand le prêt est fait, ou annulée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('prets.reservations', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->foreignUuid('serie_id')->nullable()->index()->constrained('stock.series');
            $t->decimal('quantite', 14, 3)->default(1);
            $t->foreignUuid('demandeur_id')->index()->constrained('socle.demandeurs');
            $t->string('agent', 200);
            $t->date('du');
            $t->date('au');
            $t->string('motif', 250);
            $t->string('statut', 10)->default('ACTIVE');                           // ACTIVE | HONOREE | ANNULEE
            $t->foreignUuid('pret_id')->nullable()->constrained('prets.prets');
            $t->text('motif_annulation')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
            $t->index(['statut', 'du', 'au']);
        });
        DB::statement("alter table prets.reservations add constraint reservations_statut_valide check (statut in ('ACTIVE', 'HONOREE', 'ANNULEE'))");
        DB::statement('alter table prets.reservations add constraint reservations_periode check (du <= au)');
        DB::statement('alter table prets.reservations add constraint reservations_quantite check (quantite > 0)');
    }

    public function down(): void
    {
        DB::statement('drop table if exists prets.reservations');
    }
};
