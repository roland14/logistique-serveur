<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock : emplacements, bons (pièces) numérotés sans trou, mouvements et soldes.
 *
 * Principes :
 *  - le stock découle des mouvements ; un mouvement n'est jamais modifié ni effacé (la base l'interdit) ;
 *  - une erreur se corrige en annulant le bon : un bon d'annulation (AN) passe les mouvements inverses ;
 *  - la table « stocks » garde le solde courant par site, emplacement et article, mis à jour dans la même
 *    transaction que les mouvements ; une contrainte interdit tout solde négatif, même en cas de saisies simultanées.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Rayon, casier, zone : A-01-02, QUARANTAINE… Chaque site a au moins l'emplacement GENERAL.
        Schema::create('stock.emplacements', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');
            $t->string('code', 30);
            $t->string('libelle', 120)->nullable();
            $t->string('type_emplacement', 20)->default('STOCKAGE');  // STOCKAGE | QUARANTAINE | RECEPTION | EXPEDITION
            $t->integer('ordre_prelevement')->default(100);            // plus petit = prélevé en premier
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
            $t->unique(['site_id', 'code']);
        });
        DB::statement("alter table stock.emplacements add constraint emplacements_type_valide
            check (type_emplacement in ('STOCKAGE', 'QUARANTAINE', 'RECEPTION', 'EXPEDITION'))");

        // Dernier numéro attribué par type de bon, site et année. La ligne reste verrouillée jusqu'à la fin de la
        // transaction : deux saisies simultanées n'obtiennent jamais le même numéro, et un échec ne laisse pas de trou.
        Schema::create('stock.compteurs_pieces', function (Blueprint $t) {
            $t->string('type_piece', 4);
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['type_piece', 'site_id', 'annee']);
        });

        // Bon : BE (entrée), BS (sortie), AN (annulation) ; BT, BR (transferts) et AJ (inventaire) viendront ensuite.
        Schema::create('stock.pieces', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                        // BS-PN-26-00045
            $t->string('type_piece', 4);
            $t->string('nature', 30);
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->date('date_piece');
            $t->string('statut', 12)->default('VALIDE');               // VALIDE | ANNULE
            $t->string('fournisseur', 150)->nullable();
            $t->string('numero_bl', 60)->nullable();
            $t->foreignUuid('direction_id')->nullable()->constrained('socle.directions');
            $t->string('demandeur', 150)->nullable();
            $t->string('beneficiaire', 150)->nullable();
            $t->string('projet', 120)->nullable();
            $t->string('reference_externe', 80)->nullable();
            $t->text('commentaire')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->uuid('piece_origine_id')->nullable();                  // pour un AN : le bon annulé
            $t->uuid('annulee_par_piece_id')->nullable();              // pour un bon annulé : son AN
            $t->string('motif_annulation', 250)->nullable();
            $t->colonnesSuivi();
            $t->index(['site_id', 'date_piece']);
        });
        // Clés vers la même table : ajoutées après la création, une fois la clé primaire en place.
        Schema::table('stock.pieces', function (Blueprint $t) {
            $t->foreign('piece_origine_id')->references('id')->on('stock.pieces');
            $t->foreign('annulee_par_piece_id')->references('id')->on('stock.pieces');
        });
        DB::statement("alter table stock.pieces add constraint pieces_type_valide check (type_piece in ('BE', 'BS', 'AN', 'BT', 'BR', 'AJ'))");
        DB::statement("alter table stock.pieces add constraint pieces_statut_valide check (statut in ('VALIDE', 'ANNULE'))");

        // Une ligne de bon = un mouvement : +quantité (entrée) ou -quantité (sortie) sur un emplacement.
        Schema::create('stock.mouvements', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('piece_id')->index()->constrained('stock.pieces');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('emplacement_id')->constrained('stock.emplacements');
            $t->smallInteger('sens');                                  // 1 entrée, -1 sortie
            $t->decimal('quantite', 14, 3);
            $t->date('date_mouvement');
            $t->uuid('mouvement_origine_id')->nullable();              // pour une annulation : le mouvement inversé
            $t->timestampTz('cree_le')->useCurrent();
            $t->unique(['piece_id', 'ligne']);
            $t->index(['article_id', 'site_id', 'date_mouvement']);
        });
        Schema::table('stock.mouvements', function (Blueprint $t) {
            $t->foreign('mouvement_origine_id')->references('id')->on('stock.mouvements');
        });
        // Ordre d'enregistrement : départage les mouvements d'une même date dans la fiche de stock.
        DB::statement('alter table stock.mouvements add column sequence bigint generated always as identity');
        DB::statement('alter table stock.mouvements add constraint mouvements_quantite_positive check (quantite > 0)');
        DB::statement('alter table stock.mouvements add constraint mouvements_sens_valide check (sens in (-1, 1))');

        // Un mouvement ne se modifie pas et ne s'efface pas : la base le refuse, quel que soit le programme.
        DB::unprepared(<<<'SQL'
            create or replace function stock.mouvements_immuables() returns trigger language plpgsql as $$
            begin
                raise exception 'Un mouvement de stock ne se modifie pas et ne s''efface pas : annulez le bon.';
            end
            $$;
            create trigger mouvements_immuables before update or delete on stock.mouvements
                for each row execute function stock.mouvements_immuables();
            SQL);

        // Solde courant par site, emplacement et article. Jamais négatif.
        Schema::create('stock.stocks', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('emplacement_id')->constrained('stock.emplacements');
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->decimal('quantite', 14, 3)->default(0);
            $t->timestampTz('modifie_le')->useCurrent();
            $t->primary(['site_id', 'emplacement_id', 'article_id']);
        });
        DB::statement('alter table stock.stocks add constraint stocks_jamais_negatif check (quantite >= 0)');
    }

    public function down(): void
    {
        foreach (['stocks', 'mouvements', 'pieces', 'compteurs_pieces', 'emplacements'] as $table) {
            Schema::dropIfExists("stock.{$table}");
        }
        DB::statement('drop function if exists stock.mouvements_immuables()');
    }
};
