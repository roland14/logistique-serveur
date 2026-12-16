<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Prêts de matériel aux agents (soudeuse, OTDR, groupe électrogène, outillage…) et affectations durables (ordinateur,
 * téléphone, EPI), avec leur retour au magasin.
 *  - Le prêt sort le matériel du stock par un bon de sortie de nature PRET : il n'est pas compté comme consommé.
 *  - Le retour le fait rentrer par un bon d'entrée RETOUR_PRET, avec son état (bon, à réviser, en panne) ; un
 *    outil perdu ne rentre pas et son numéro de série passe « perdu ».
 *  - stock.retours_sortie relie le bon d'entrée RETOUR_SORTIE (matériel sorti en consommation et rendu) au bon de
 *    sortie d'origine : la consommation nette en tient compte.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create schema if not exists prets');

        Schema::create('prets.compteurs', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->smallInteger('annee');
            $t->integer('dernier_numero')->default(0);
            $t->primary(['site_id', 'annee']);
        });

        Schema::create('prets.prets', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 30)->unique();
            $t->string('type_pret', 12)->default('PRET');                         // PRET | AFFECTATION
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');
            $t->foreignUuid('demandeur_id')->index()->constrained('socle.demandeurs');
            $t->string('agent', 200);                                              // nom et matricule au moment du prêt
            $t->string('motif', 250);
            $t->string('lieu', 200)->nullable();                                   // site d'intervention, chantier…
            $t->string('projet', 150)->nullable();
            $t->date('date_pret');
            $t->date('retour_prevu')->nullable();                                  // vide pour une affectation durable
            $t->string('statut', 10)->default('EN_COURS');                         // EN_COURS | RENDU | ANNULE
            $t->foreignUuid('piece_sortie_id')->constrained('stock.pieces');
            $t->text('commentaire')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->timestampTz('clos_le')->nullable();
            $t->text('motif_annulation')->nullable();
            $t->colonnesSuivi();
            $t->index(['statut', 'retour_prevu']);
        });
        DB::statement("alter table prets.prets add constraint prets_type_valide check (type_pret in ('PRET', 'AFFECTATION'))");
        DB::statement("alter table prets.prets add constraint prets_statut_valide check (statut in ('EN_COURS', 'RENDU', 'ANNULE'))");
        DB::statement("alter table prets.prets add constraint prets_retour_prevu check (type_pret = 'AFFECTATION' or retour_prevu is not null)");

        Schema::create('prets.lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('pret_id')->index()->constrained('prets.prets');
            $t->smallInteger('ligne');
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->foreignUuid('serie_id')->nullable()->index()->constrained('stock.series');
            $t->foreignUuid('lot_id')->nullable()->constrained('stock.lots');
            $t->decimal('quantite', 14, 3);
            $t->decimal('quantite_rendue', 14, 3)->default(0);
            $t->decimal('quantite_perdue', 14, 3)->default(0);
            $t->decimal('compteur_depart', 14, 2)->nullable();                     // compteur d'arcs, heures… au départ
            $t->decimal('compteur_retour', 14, 2)->nullable();
            $t->string('dernier_etat', 10)->nullable();                            // état au dernier retour
            $t->unique(['pret_id', 'ligne']);
        });
        DB::statement('alter table prets.lignes add constraint prets_lignes_quantites
            check (quantite > 0 and quantite_rendue >= 0 and quantite_perdue >= 0 and quantite_rendue + quantite_perdue <= quantite)');

        Schema::create('prets.retours', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('pret_id')->index()->constrained('prets.prets');
            $t->date('date_retour');
            $t->foreignUuid('piece_entree_id')->nullable()->constrained('stock.pieces');   // vide si tout est perdu
            $t->text('commentaire')->nullable();
            $t->foreignUuid('recu_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
        });

        Schema::create('prets.retour_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('retour_id')->index()->constrained('prets.retours');
            $t->foreignUuid('ligne_id')->index()->constrained('prets.lignes');
            $t->decimal('quantite', 14, 3);
            $t->string('etat', 10);                                                // BON | A_REVISER | EN_PANNE | PERDU
            $t->decimal('compteur', 14, 2)->nullable();
            $t->string('remarque', 250)->nullable();
        });
        DB::statement("alter table prets.retour_lignes add constraint prets_retour_etat_valide
            check (etat in ('BON', 'A_REVISER', 'EN_PANNE', 'PERDU'))");
        DB::statement('alter table prets.retour_lignes add constraint prets_retour_quantite check (quantite > 0)');

        Schema::create('stock.retours_sortie', function (Blueprint $t) {
            $t->foreignUuid('piece_retour_id')->primary()->constrained('stock.pieces');     // bon d'entrée RETOUR_SORTIE
            $t->foreignUuid('piece_sortie_id')->index()->constrained('stock.pieces');       // bon de sortie d'origine
        });

        DB::statement("comment on schema prets is 'Prêts de matériel et affectations aux agents, et leurs retours'");
    }

    public function down(): void
    {
        DB::statement('drop table if exists stock.retours_sortie');
        DB::statement('drop schema if exists prets cascade');
    }
};
