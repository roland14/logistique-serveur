<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock, compléments :
 *  - transferts entre sites (marchandise en transit, réception avec écarts motivés) ;
 *  - bons d'ajustement (AJ) et de déplacement interne (DP, dont mise en quarantaine et libération) ;
 *  - immuabilité garantie par la base : bons, mouvements, transferts, compteurs et journal d'audit
 *    ne peuvent être ni effacés ni réécrits, quel que soit le programme qui s'y connecte.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ------------------------------------------------------------ bons : nouveaux types, motif
        DB::statement('alter table stock.pieces drop constraint pieces_type_valide');
        DB::statement("alter table stock.pieces add constraint pieces_type_valide
            check (type_piece in ('BE', 'BS', 'AN', 'BT', 'BR', 'AJ', 'DP'))");
        Schema::table('stock.pieces', function (Blueprint $t) {
            $t->string('motif', 250)->nullable();       // obligatoire pour ajustements, quarantaine et annulations
        });

        // ------------------------------------------------------------ transferts entre sites
        Schema::create('stock.transferts', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                       // numéro du bon d'expédition (BT)
            $t->foreignUuid('site_depart_id')->index()->constrained('socle.sites');
            $t->foreignUuid('site_arrivee_id')->index()->constrained('socle.sites');
            $t->string('statut', 20)->default('EN_TRANSIT')->index(); // EN_TRANSIT | RECU | RECU_AVEC_ECART | ANNULE
            $t->date('date_expedition');
            $t->date('date_reception')->nullable();
            $t->string('transporteur', 150)->nullable();
            $t->string('vehicule', 60)->nullable();
            $t->string('chauffeur', 150)->nullable();
            $t->text('commentaire')->nullable();
            $t->text('commentaire_reception')->nullable();
            $t->foreignUuid('piece_expedition_id')->constrained('stock.pieces');
            $t->foreignUuid('piece_reception_id')->nullable()->constrained('stock.pieces');
            $t->foreignUuid('expedie_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('recu_par')->nullable()->constrained('socle.utilisateurs');
            $t->string('motif_annulation', 250)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement('alter table stock.transferts add constraint transferts_sites_differents check (site_depart_id <> site_arrivee_id)');
        DB::statement("alter table stock.transferts add constraint transferts_statut_valide
            check (statut in ('EN_TRANSIT', 'RECU', 'RECU_AVEC_ECART', 'ANNULE'))");

        Schema::create('stock.transfert_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('transfert_id')->index()->constrained('stock.transferts');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite_expediee', 14, 3);
            $t->decimal('quantite_recue', 14, 3)->nullable();
            $t->string('motif_ecart', 250)->nullable();
            $t->foreignUuid('emplacement_reception_id')->nullable()->constrained('stock.emplacements');
            $t->unique(['transfert_id', 'ligne']);
        });
        DB::statement('alter table stock.transfert_lignes add constraint transfert_lignes_expedie_positif check (quantite_expediee > 0)');
        DB::statement('alter table stock.transfert_lignes add constraint transfert_lignes_recu_coherent
            check (quantite_recue is null or (quantite_recue >= 0 and quantite_recue <= quantite_expediee))');

        // ------------------------------------------------------------ immuabilité garantie par la base
        DB::unprepared(<<<'SQL'
            -- Un bon ne change plus, sauf pour être annulé une seule fois (statut, bon d'annulation, motif).
            create or replace function stock.pieces_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un bon ne s''efface pas : annulez-le.';
                end if;
                if (to_jsonb(new) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   is distinct from (to_jsonb(old) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   or old.statut <> 'VALIDE' then
                    raise exception 'Le bon % ne se modifie pas (seule son annulation est possible, une seule fois).', old.numero;
                end if;
                return new;
            end
            $$;
            create trigger pieces_immuables before update or delete on stock.pieces
                for each row execute function stock.pieces_immuables();

            -- Un transfert ne change que pour être réceptionné ou annulé, une seule fois.
            create or replace function stock.transferts_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un transfert ne s''efface pas : annulez-le.';
                end if;
                if (to_jsonb(new) - array['statut', 'date_reception', 'piece_reception_id', 'recu_par', 'commentaire_reception',
                                          'motif_annulation', 'modifie_le'])
                   is distinct from (to_jsonb(old) - array['statut', 'date_reception', 'piece_reception_id', 'recu_par',
                                          'commentaire_reception', 'motif_annulation', 'modifie_le'])
                   or old.statut <> 'EN_TRANSIT' then
                    raise exception 'Le transfert % ne se modifie pas (seules sa réception ou son annulation, une seule fois).', old.numero;
                end if;
                return new;
            end
            $$;
            create trigger transferts_immuables before update or delete on stock.transferts
                for each row execute function stock.transferts_immuables();

            -- Une ligne de transfert reçoit sa quantité reçue une seule fois.
            create or replace function stock.transfert_lignes_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une ligne de transfert ne s''efface pas.';
                end if;
                if (to_jsonb(new) - array['quantite_recue', 'motif_ecart', 'emplacement_reception_id'])
                   is distinct from (to_jsonb(old) - array['quantite_recue', 'motif_ecart', 'emplacement_reception_id'])
                   or old.quantite_recue is not null then
                    raise exception 'Cette ligne de transfert est déjà réceptionnée : elle ne se modifie plus.';
                end if;
                return new;
            end
            $$;
            create trigger transfert_lignes_immuables before update or delete on stock.transfert_lignes
                for each row execute function stock.transfert_lignes_immuables();

            -- Un compteur de numéros ne recule jamais et n'avance que d'un pas : pas de trou, pas de doublon.
            create or replace function stock.compteurs_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un compteur de numéros ne s''efface pas.';
                end if;
                if (new.type_piece, new.site_id, new.annee) is distinct from (old.type_piece, old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_immuables before update or delete on stock.compteurs_pieces
                for each row execute function stock.compteurs_immuables();

            -- Le journal d'audit ne s'écrit qu'en ajout.
            create or replace function socle.journal_immuable() returns trigger language plpgsql as $$
            begin
                raise exception 'Le journal d''audit ne se modifie pas et ne s''efface pas.';
            end
            $$;
            create trigger journal_immuable before update or delete on socle.journal_audit
                for each row execute function socle.journal_immuable();

            -- Vider une table d'un coup (TRUNCATE) est aussi interdit.
            create or replace function stock.vidage_interdit() returns trigger language plpgsql as $$
            begin
                raise exception 'La table %.% ne peut pas être vidée.', tg_table_schema, tg_table_name;
            end
            $$;
            create trigger vidage_interdit before truncate on stock.pieces for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.mouvements for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.transferts for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.transfert_lignes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on stock.compteurs_pieces for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on socle.journal_audit for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists vidage_interdit on socle.journal_audit;
            drop trigger if exists journal_immuable on socle.journal_audit;
            drop function if exists socle.journal_immuable();
            drop trigger if exists vidage_interdit on stock.pieces;
            drop trigger if exists vidage_interdit on stock.mouvements;
            drop trigger if exists vidage_interdit on stock.compteurs_pieces;
            drop trigger if exists pieces_immuables on stock.pieces;
            drop trigger if exists compteurs_immuables on stock.compteurs_pieces;
            SQL);
        Schema::dropIfExists('stock.transfert_lignes');
        Schema::dropIfExists('stock.transferts');
        DB::unprepared(<<<'SQL'
            drop function if exists stock.vidage_interdit();
            drop function if exists stock.pieces_immuables();
            drop function if exists stock.transferts_immuables();
            drop function if exists stock.transfert_lignes_immuables();
            drop function if exists stock.compteurs_immuables();
            SQL);
        Schema::table('stock.pieces', fn (Blueprint $t) => $t->dropColumn('motif'));
        DB::statement('alter table stock.pieces drop constraint pieces_type_valide');
        DB::statement("alter table stock.pieces add constraint pieces_type_valide check (type_piece in ('BE', 'BS', 'AN', 'BT', 'BR', 'AJ'))");
    }
};
