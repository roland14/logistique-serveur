<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock : inventaires et clôtures de période.
 *  - inventaire : photo du stock d'une zone, comptage à l'aveugle, validation par une autre personne, bon d'ajustement ;
 *    pendant le comptage, aucun mouvement n'est possible dans la zone ;
 *  - clôture : plus aucun mouvement daté d'une période clôturée.
 * Un inventaire validé ou annulé, ses lignes et les clôtures ne se modifient plus et ne s'effacent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock.inventaires', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                        // INV-PN-26-00003
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->string('type_inventaire', 12);                         // COMPLET | PARTIEL | TOURNANT
            $t->string('libelle', 150)->nullable();
            $t->string('statut', 12)->default('EN_COURS');             // EN_COURS | VALIDE | ANNULE
            $t->date('date_inventaire');
            $t->jsonb('emplacement_ids')->nullable();                 // périmètre : null = tous
            $t->jsonb('article_ids')->nullable();
            $t->foreignUuid('famille_id')->nullable()->constrained('catalogue.familles');
            $t->text('commentaire')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('valide_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('valide_le')->nullable();
            $t->foreignUuid('piece_ajustement_id')->nullable()->constrained('stock.pieces');
            $t->string('motif_annulation', 250)->nullable();
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
        });
        DB::statement("alter table stock.inventaires add constraint inventaires_type_valide check (type_inventaire in ('COMPLET', 'PARTIEL', 'TOURNANT'))");
        DB::statement("alter table stock.inventaires add constraint inventaires_statut_valide check (statut in ('EN_COURS', 'VALIDE', 'ANNULE'))");

        Schema::create('stock.inventaire_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('inventaire_id')->index()->constrained('stock.inventaires');
            $t->foreignUuid('emplacement_id')->constrained('stock.emplacements');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->foreignUuid('lot_id')->nullable()->constrained('stock.lots');
            $t->decimal('quantite_theorique', 14, 3);
            $t->decimal('quantite_comptee', 14, 3)->nullable();
            $t->jsonb('series_comptees')->nullable();
            $t->boolean('ajoutee_au_comptage')->default(false);       // trouvée sur place, absente de la feuille
            $t->string('commentaire', 250)->nullable();
            $t->foreignUuid('compte_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('compte_le')->nullable();
        });
        DB::statement('create unique index inventaire_lignes_cle on stock.inventaire_lignes
            (inventaire_id, emplacement_id, article_id, lot_id) nulls not distinct');
        DB::statement('alter table stock.inventaire_lignes add constraint inventaire_lignes_quantites_positives
            check (quantite_theorique >= 0 and (quantite_comptee is null or quantite_comptee >= 0))');

        Schema::create('stock.clotures', function (Blueprint $t) {
            $t->cleUuid();
            $t->date('date_cloture')->unique();
            $t->string('motif', 250)->nullable();
            $t->text('controles_forces')->nullable();                 // contrôles non satisfaits, acceptés par le responsable
            $t->foreignUuid('cloture_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
        });

        DB::unprepared(<<<'SQL'
            -- Un inventaire validé ou annulé ne bouge plus ; un inventaire ne s'efface jamais.
            create or replace function stock.inventaires_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un inventaire ne s''efface pas : annulez-le.';
                end if;
                if old.statut <> 'EN_COURS' then
                    raise exception 'L''inventaire % est clos : il ne se modifie plus.', old.numero;
                end if;
                return new;
            end
            $$;
            create trigger inventaires_immuables before update or delete on stock.inventaires
                for each row execute function stock.inventaires_immuables();

            -- Les lignes ne changent que tant que l'inventaire est en cours.
            create or replace function stock.inventaire_lignes_immuables() returns trigger language plpgsql as $$
            declare statut_inventaire text;
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une ligne d''inventaire ne s''efface pas.';
                end if;
                select statut into statut_inventaire from stock.inventaires where id = new.inventaire_id;
                if statut_inventaire <> 'EN_COURS' then
                    raise exception 'Cet inventaire est clos : ses lignes ne se modifient plus.';
                end if;
                return new;
            end
            $$;
            create trigger inventaire_lignes_immuables before insert or update or delete on stock.inventaire_lignes
                for each row execute function stock.inventaire_lignes_immuables();

            create or replace function stock.clotures_immuables() returns trigger language plpgsql as $$
            begin
                raise exception 'Une clôture ne se modifie pas et ne s''efface pas.';
            end
            $$;
            create trigger clotures_immuables before update or delete on stock.clotures
                for each row execute function stock.clotures_immuables();

            create trigger vidage_interdit before truncate on stock.inventaires for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.inventaire_lignes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.clotures for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock.clotures');
        Schema::dropIfExists('stock.inventaire_lignes');
        Schema::dropIfExists('stock.inventaires');
        DB::unprepared(<<<'SQL'
            drop function if exists stock.inventaires_immuables();
            drop function if exists stock.inventaire_lignes_immuables();
            drop function if exists stock.clotures_immuables();
            SQL);
    }
};
