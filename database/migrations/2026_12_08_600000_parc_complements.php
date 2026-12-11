<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Parc auto complet :
 *  - cartes carburant (affectées à un véhicule, plafond mensuel) et rapprochement avec le relevé du pétrolier ;
 *  - sinistres (accident, vol, bris de glace…) : déclaration, suivi de l'assurance, immobilisation du véhicule ;
 *  - pneus : numéro, montage par position, démontage, kilomètres parcourus, réforme ;
 *  - réservation des véhicules de pool : demande, confirmation sans chevauchement, départ en mission.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ------------------------------------------------------------ cartes carburant
        Schema::create('parc.cartes_carburant', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();
            $t->string('emetteur', 80);                                          // Total, Puma, SNPC…
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('vehicule_id')->nullable()->index()->constrained('parc.vehicules');
            $t->decimal('plafond_mensuel', 14, 2)->nullable();
            $t->date('date_expiration')->nullable();
            $t->string('statut', 10)->default('ACTIVE');                        // ACTIVE | BLOQUEE | RESILIEE
            $t->string('commentaire', 250)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.cartes_carburant add constraint cartes_statut_valide check (statut in ('ACTIVE', 'BLOQUEE', 'RESILIEE'))");

        Schema::table('parc.pleins', function (Blueprint $t) {
            $t->foreignUuid('carte_id')->nullable()->index()->constrained('parc.cartes_carburant');
        });

        // Lignes du relevé du pétrolier ; le rapprochement avec les pleins saisis est calculé à la demande
        Schema::create('parc.transactions_carte', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('carte_id')->index()->constrained('parc.cartes_carburant');
            $t->date('date_transaction');
            $t->decimal('litres', 8, 2)->nullable();
            $t->decimal('montant', 14, 2);
            $t->string('station', 150)->nullable();
            $t->string('reference', 60);                                         // numéro de transaction du pétrolier
            $t->foreignUuid('importe_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
            $t->unique(['carte_id', 'reference']);
        });

        // ------------------------------------------------------------ sinistres
        Schema::create('parc.sinistres', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                  // SIN-BZV-26-00001
            $t->foreignUuid('vehicule_id')->index()->constrained('parc.vehicules');
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('chauffeur_id')->nullable()->constrained('parc.chauffeurs');
            $t->foreignUuid('mission_id')->nullable()->constrained('parc.missions');
            $t->string('type_sinistre', 12);                                     // ACCIDENT | VOL | INCENDIE | BRIS_GLACE | VANDALISME | AUTRE
            $t->timestampTz('survenu_le');
            $t->string('lieu', 200);
            $t->text('description');
            $t->boolean('blesses')->default(false);
            $t->boolean('tiers_implique')->default(false);
            $t->string('tiers', 500)->nullable();                                // nom, véhicule, assureur du tiers
            $t->boolean('constat_amiable')->default(false);
            $t->string('rapport_police', 60)->nullable();
            $t->string('responsabilite', 10)->default('INCONNUE');              // INCONNUE | NOTRE | TIERS | PARTAGEE
            $t->boolean('immobilise')->default(false);
            $t->date('declare_assurance_le')->nullable();
            $t->string('dossier_assurance', 60)->nullable();
            $t->decimal('montant_estime', 14, 2)->nullable();
            $t->decimal('franchise', 14, 2)->nullable();
            $t->decimal('montant_indemnise', 14, 2)->nullable();
            $t->foreignUuid('entretien_id')->nullable()->constrained('parc.entretiens');   // réparation
            $t->string('statut', 12)->default('DECLARE');                       // DECLARE | EN_EXPERTISE | EN_REPARATION | CLOS
            $t->string('conclusion', 500)->nullable();
            $t->foreignUuid('declare_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('clos_par')->nullable()->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.sinistres add constraint sinistres_valeurs_valides check (
            type_sinistre in ('ACCIDENT', 'VOL', 'INCENDIE', 'BRIS_GLACE', 'VANDALISME', 'AUTRE')
            and responsabilite in ('INCONNUE', 'NOTRE', 'TIERS', 'PARTAGEE')
            and statut in ('DECLARE', 'EN_EXPERTISE', 'EN_REPARATION', 'CLOS'))");

        // ------------------------------------------------------------ pneus
        Schema::create('parc.pneus', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                  // numéro de série (ou marquage interne)
            $t->string('marque', 60);
            $t->string('dimension', 30);                                         // 265/65 R17
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->date('date_achat')->nullable();
            $t->decimal('cout', 14, 2)->nullable();
            $t->string('statut', 10)->default('EN_STOCK');                      // EN_STOCK | MONTE | REFORME
            $t->foreignUuid('vehicule_id')->nullable()->index()->constrained('parc.vehicules');
            $t->string('position', 6)->nullable();                              // AVG, AVD, ARG, ARD, ARGI, ARDI, SEC…
            $t->integer('km_montage')->nullable();
            $t->integer('km_parcourus')->default(0);
            $t->string('motif_reforme', 250)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.pneus add constraint pneus_etat_coherent check (
            statut in ('EN_STOCK', 'MONTE', 'REFORME')
            and (statut = 'MONTE') = (vehicule_id is not null and position is not null and km_montage is not null))");
        DB::statement("create unique index pneus_une_position on parc.pneus (vehicule_id, position) where statut = 'MONTE'");

        Schema::create('parc.pneus_mouvements', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('pneu_id')->index()->constrained('parc.pneus');
            $t->string('type_mouvement', 10);                                    // MONTAGE | DEMONTAGE | REFORME
            $t->foreignUuid('vehicule_id')->nullable()->constrained('parc.vehicules');
            $t->string('position', 6)->nullable();
            $t->integer('kilometrage')->nullable();
            $t->decimal('profondeur_mm', 4, 1)->nullable();                      // usure de la bande de roulement
            $t->string('motif', 250)->nullable();
            $t->foreignUuid('saisi_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
        });

        // ------------------------------------------------------------ réservations des véhicules de pool
        Schema::create('parc.reservations', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('demandeur_id')->constrained('socle.utilisateurs');
            $t->string('motif', 250);
            $t->string('destination', 150);
            $t->timestampTz('debut');
            $t->timestampTz('fin');
            $t->integer('passagers')->default(1);
            $t->boolean('avec_chauffeur')->default(true);
            $t->string('type_vehicule', 12)->nullable();                        // souhait : PICKUP, VL…
            $t->foreignUuid('vehicule_id')->nullable()->constrained('parc.vehicules');
            $t->foreignUuid('chauffeur_id')->nullable()->constrained('parc.chauffeurs');
            $t->string('statut', 10)->default('DEMANDEE');                      // DEMANDEE | CONFIRMEE | REFUSEE | ANNULEE | UTILISEE
            $t->foreignUuid('traitee_par')->nullable()->constrained('socle.utilisateurs');
            $t->string('motif_refus', 250)->nullable();
            $t->foreignUuid('mission_id')->nullable()->constrained('parc.missions');
            $t->colonnesSuivi();
            $t->index(['vehicule_id', 'debut']);
        });
        DB::statement("alter table parc.reservations add constraint reservations_valeurs_valides check (
            fin > debut and passagers between 1 and 60
            and statut in ('DEMANDEE', 'CONFIRMEE', 'REFUSEE', 'ANNULEE', 'UTILISEE')
            and (statut not in ('CONFIRMEE', 'UTILISEE') or vehicule_id is not null))");

        // ------------------------------------------------------------ immuabilité
        DB::unprepared(<<<'SQL'
            create or replace function parc.sinistres_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un sinistre ne s''efface pas.';
                end if;
                if old.statut = 'CLOS' then
                    raise exception 'Le sinistre % est clos : il ne se modifie plus.', old.numero;
                end if;
                if (new.numero, new.vehicule_id, new.survenu_le, new.declare_par) is distinct from (old.numero, old.vehicule_id, old.survenu_le, old.declare_par) then
                    raise exception 'Le numéro, le véhicule, la date et l''auteur d''une déclaration de sinistre ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger sinistres_immuables before update or delete on parc.sinistres
                for each row execute function parc.sinistres_immuables();

            create or replace function parc.reservations_closes() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une réservation ne s''efface pas : annulez-la.';
                end if;
                if old.statut in ('REFUSEE', 'ANNULEE', 'UTILISEE') then
                    raise exception 'Cette réservation est close : elle ne se modifie plus.';
                end if;
                return new;
            end
            $$;
            create trigger reservations_closes before update or delete on parc.reservations
                for each row execute function parc.reservations_closes();

            create or replace function parc.pneus_reformes() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un pneu ne s''efface pas : réformez-le.';
                end if;
                if old.statut = 'REFORME' then
                    raise exception 'Le pneu % est réformé : il ne se modifie plus.', old.numero;
                end if;
                if new.km_parcourus < old.km_parcourus then
                    raise exception 'Les kilomètres parcourus par un pneu ne diminuent pas.';
                end if;
                return new;
            end
            $$;
            create trigger pneus_reformes before update or delete on parc.pneus for each row execute function parc.pneus_reformes();

            create or replace function parc.ajout_seulement() returns trigger language plpgsql as $$
            begin
                raise exception 'La table %.% ne s''écrit qu''en ajout.', tg_table_schema, tg_table_name;
            end
            $$;
            create trigger ajout_seulement before update or delete on parc.pneus_mouvements
                for each statement execute function parc.ajout_seulement();
            create trigger ajout_seulement before update or delete on parc.transactions_carte
                for each statement execute function parc.ajout_seulement();
            SQL);
        foreach (['cartes_carburant', 'transactions_carte', 'sinistres', 'pneus', 'pneus_mouvements', 'reservations'] as $table) {
            DB::statement("create trigger vidage_interdit before truncate on parc.{$table} for each statement execute function stock.vidage_interdit()");
        }
    }

    public function down(): void
    {
        foreach (['reservations', 'pneus_mouvements', 'pneus', 'sinistres', 'transactions_carte'] as $table) {
            Schema::dropIfExists("parc.{$table}");
        }
        Schema::table('parc.pleins', fn (Blueprint $t) => $t->dropConstrainedForeignId('carte_id'));
        Schema::dropIfExists('parc.cartes_carburant');
        foreach (['sinistres_immuables()', 'reservations_closes()', 'pneus_reformes()', 'ajout_seulement()'] as $f) {
            DB::statement("drop function if exists parc.{$f}");
        }
    }
};
