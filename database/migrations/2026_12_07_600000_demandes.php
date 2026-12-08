<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Demandes : les directions demandent du matériel au magasin.
 * Cycle : saisie (SOUMISE) -> approbation, ligne par ligne (APPROUVEE) ou rejet (REJETEE) -> service par un ou
 * plusieurs bons de sortie -> clôture du reliquat (CLOTUREE). Annulation possible tant que rien n'est servi.
 * Les quantités servies se lisent dans les bons de sortie encore valides : annuler un bon les rend à la demande.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('demandes.compteurs', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['site_id', 'annee']);
        });

        Schema::create('demandes.demandes', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                        // DEM-PN-26-00012
            $t->foreignUuid('site_id')->constrained('socle.sites');   // magasin qui sert
            $t->foreignUuid('direction_id')->constrained('socle.directions');
            $t->string('demandeur', 150);                              // personne qui demande, dans la direction
            $t->string('service', 150)->nullable();
            $t->string('objet', 250);                                  // pour quoi faire (chantier, panne, projet…)
            $t->string('priorite', 10)->default('NORMALE');           // NORMALE | URGENTE
            $t->date('date_demande');
            $t->date('date_souhaitee')->nullable();
            $t->string('canal', 10)->default('MAGASIN');              // MAGASIN (saisie par le magasinier) | DIRECTION
            $t->string('statut', 12)->default('SOUMISE');             // SOUMISE | APPROUVEE | REJETEE | CLOTUREE | ANNULEE
            $t->text('commentaire')->nullable();
            $t->foreignUuid('saisie_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('traitee_par')->nullable()->constrained('socle.utilisateurs');  // approbation ou rejet
            $t->timestampTz('traitee_le')->nullable();
            $t->string('commentaire_traitement', 250)->nullable();
            $t->foreignUuid('cloturee_par')->nullable()->constrained('socle.utilisateurs');
            $t->string('motif_cloture', 250)->nullable();               // clôture du reliquat ou annulation
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
            $t->index('direction_id');
        });
        DB::statement("alter table demandes.demandes add constraint demandes_statut_valide
            check (statut in ('SOUMISE', 'APPROUVEE', 'REJETEE', 'CLOTUREE', 'ANNULEE'))");
        DB::statement("alter table demandes.demandes add constraint demandes_priorite_valide check (priorite in ('NORMALE', 'URGENTE'))");
        DB::statement("alter table demandes.demandes add constraint demandes_canal_valide check (canal in ('MAGASIN', 'DIRECTION'))");

        Schema::create('demandes.lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('demande_id')->index()->constrained('demandes.demandes');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite_demandee', 14, 3);
            $t->decimal('quantite_approuvee', 14, 3)->nullable();
            $t->string('commentaire', 250)->nullable();
            $t->unique(['demande_id', 'ligne']);
        });
        DB::statement('alter table demandes.lignes add constraint lignes_quantites_coherentes
            check (quantite_demandee > 0 and (quantite_approuvee is null or (quantite_approuvee >= 0 and quantite_approuvee <= quantite_demandee)))');

        // Ce que chaque bon de sortie a servi, ligne par ligne.
        Schema::create('demandes.livraisons', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('ligne_id')->index()->constrained('demandes.lignes');
            $t->foreignUuid('piece_id')->index()->constrained('stock.pieces');
            $t->decimal('quantite', 14, 3);
            $t->timestampTz('cree_le')->useCurrent();
        });
        DB::statement('alter table demandes.livraisons add constraint livraisons_quantite_positive check (quantite > 0)');

        DB::unprepared(<<<'SQL'
            -- Une demande traitée jusqu'au bout (rejetée, clôturée, annulée) ne change plus ; aucune ne s'efface.
            create or replace function demandes.demandes_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une demande ne s''efface pas : annulez-la.';
                end if;
                if old.statut in ('REJETEE', 'CLOTUREE', 'ANNULEE') then
                    raise exception 'La demande % est close : elle ne se modifie plus.', old.numero;
                end if;
                if (new.numero, new.site_id, new.direction_id, new.saisie_par, new.date_demande)
                   is distinct from (old.numero, old.site_id, old.direction_id, old.saisie_par, old.date_demande) then
                    raise exception 'Le numéro, le magasin, la direction, l''auteur et la date d''une demande ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger demandes_immuables before update or delete on demandes.demandes
                for each row execute function demandes.demandes_immuables();

            -- Les lignes ne changent que tant que la demande attend son approbation.
            create or replace function demandes.lignes_immuables() returns trigger language plpgsql as $$
            declare statut_demande text;
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une ligne de demande ne s''efface pas.';
                end if;
                select statut into statut_demande from demandes.demandes where id = new.demande_id;
                if statut_demande <> 'SOUMISE' then
                    raise exception 'Cette demande n''est plus en attente : ses lignes ne se modifient plus.';
                end if;
                return new;
            end
            $$;
            create trigger lignes_immuables before insert or update or delete on demandes.lignes
                for each row execute function demandes.lignes_immuables();

            create or replace function demandes.ajout_seulement() returns trigger language plpgsql as $$
            begin
                raise exception 'La table %.% ne s''écrit qu''en ajout.', tg_table_schema, tg_table_name;
            end
            $$;
            create trigger livraisons_immuables before update or delete or truncate on demandes.livraisons
                for each statement execute function demandes.ajout_seulement();

            create or replace function demandes.compteurs_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (new.site_id, new.annee) is distinct from (old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_immuables before update or delete on demandes.compteurs
                for each row execute function demandes.compteurs_immuables();
            create trigger vidage_interdit before truncate on demandes.demandes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on demandes.lignes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on demandes.compteurs for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        foreach (['livraisons', 'lignes', 'demandes', 'compteurs'] as $table) {
            Schema::dropIfExists("demandes.{$table}");
        }
        DB::unprepared(<<<'SQL'
            drop function if exists demandes.demandes_immuables();
            drop function if exists demandes.lignes_immuables();
            drop function if exists demandes.ajout_seulement();
            drop function if exists demandes.compteurs_immuables();
            SQL);
    }
};
