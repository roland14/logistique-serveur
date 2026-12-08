<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Transport : expéditions (bordereaux de livraison) du magasin vers un site, un chantier ou un client.
 * Une expédition regroupe des bons du stock (sorties, transferts) ; elle part avec une mission du parc auto
 * (véhicule + chauffeur : plusieurs expéditions sur une même mission = une tournée) ; elle est livrée avec la preuve
 * de réception (qui a reçu, quand), ou échoue avec un motif et peut être replanifiée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport.compteurs', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['site_id', 'annee']);
        });

        Schema::create('transport.expeditions', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                 // EXP-BZV-MAG-26-00031
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');     // site de départ
            $t->string('type_destination', 10);                                 // SITE | CHANTIER | CLIENT | AUTRE
            $t->foreignUuid('site_destination_id')->nullable()->constrained('socle.sites');
            $t->string('destination', 200);                                     // libellé lisible
            $t->string('adresse', 250)->nullable();
            $t->string('contact', 150)->nullable();
            $t->string('telephone', 40)->nullable();
            $t->date('date_prevue');
            $t->integer('nb_colis')->nullable();
            $t->decimal('poids_kg', 10, 2)->nullable();
            $t->string('statut', 10)->default('PREPAREE');                      // PREPAREE | EN_ROUTE | LIVREE | ECHEC | ANNULEE
            $t->foreignUuid('mission_id')->nullable()->index()->constrained('parc.missions');
            $t->timestampTz('parti_le')->nullable();
            $t->timestampTz('livre_le')->nullable();
            $t->string('receptionnaire', 150)->nullable();                      // qui a reçu, sur place
            $t->text('observations_livraison')->nullable();                     // réserves, colis abîmés…
            $t->string('motif', 250)->nullable();                               // échec ou annulation
            $t->text('commentaire')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
        });
        DB::statement("alter table transport.expeditions add constraint expeditions_type_valide
            check (type_destination in ('SITE', 'CHANTIER', 'CLIENT', 'AUTRE'))");
        DB::statement("alter table transport.expeditions add constraint expeditions_statut_valide
            check (statut in ('PREPAREE', 'EN_ROUTE', 'LIVREE', 'ECHEC', 'ANNULEE'))");
        DB::statement("alter table transport.expeditions add constraint expeditions_site_destination
            check (type_destination <> 'SITE' or site_destination_id is not null)");

        // Bons du stock transportés par l'expédition.
        Schema::create('transport.expedition_pieces', function (Blueprint $t) {
            $t->foreignUuid('expedition_id')->constrained('transport.expeditions');
            $t->foreignUuid('piece_id')->index()->constrained('stock.pieces');
            $t->primary(['expedition_id', 'piece_id']);
        });

        DB::unprepared(<<<'SQL'
            create or replace function transport.expeditions_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une expédition ne s''efface pas : annulez-la.';
                end if;
                if old.statut in ('LIVREE', 'ANNULEE') then
                    raise exception 'L''expédition % est close : elle ne se modifie plus.', old.numero;
                end if;
                if (new.numero, new.site_id, new.cree_par) is distinct from (old.numero, old.site_id, old.cree_par) then
                    raise exception 'Le numéro, le site de départ et l''auteur d''une expédition ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger expeditions_immuables before update or delete on transport.expeditions
                for each row execute function transport.expeditions_immuables();

            create or replace function transport.pieces_ajout_seulement() returns trigger language plpgsql as $$
            begin
                raise exception 'Les bons d''une expédition ne se retirent pas : annulez l''expédition.';
            end
            $$;
            create trigger pieces_ajout_seulement before update or delete or truncate on transport.expedition_pieces
                for each statement execute function transport.pieces_ajout_seulement();

            create or replace function transport.compteurs_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (new.site_id, new.annee) is distinct from (old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_immuables before update or delete on transport.compteurs
                for each row execute function transport.compteurs_immuables();
            create trigger vidage_interdit before truncate on transport.expeditions for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        foreach (['expedition_pieces', 'expeditions', 'compteurs'] as $table) {
            Schema::dropIfExists("transport.{$table}");
        }
        DB::unprepared(<<<'SQL'
            drop function if exists transport.expeditions_immuables();
            drop function if exists transport.pieces_ajout_seulement();
            drop function if exists transport.compteurs_immuables();
            SQL);
    }
};
