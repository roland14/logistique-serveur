<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Parc auto : véhicules, chauffeurs, documents (assurance, visite technique…), missions (feuilles de route),
 * carburant (avec détection des pleins suspects) et entretiens.
 * Le kilométrage d'un véhicule ne recule jamais ; les pleins et les missions closes ne se réécrivent pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parc.vehicules', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('immatriculation', 20)->unique();
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');     // site d'affectation
            $t->string('marque', 60);
            $t->string('modele', 60)->nullable();
            $t->string('type_vehicule', 12)->default('VL');                    // VL | PICKUP | CAMION | MOTO | ENGIN
            $t->string('energie', 10)->default('DIESEL');                       // DIESEL | ESSENCE
            $t->integer('annee')->nullable();
            $t->string('numero_chassis', 40)->nullable();
            $t->date('date_mise_service')->nullable();
            $t->integer('kilometrage')->default(0);
            $t->decimal('capacite_reservoir', 6, 1)->nullable();               // litres
            $t->string('statut', 12)->default('DISPONIBLE');                   // DISPONIBLE | EN_MISSION | EN_ENTRETIEN | IMMOBILISE | REFORME
            $t->text('commentaire')->nullable();
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.vehicules add constraint vehicules_type_valide check (type_vehicule in ('VL', 'PICKUP', 'CAMION', 'MOTO', 'ENGIN'))");
        DB::statement("alter table parc.vehicules add constraint vehicules_energie_valide check (energie in ('DIESEL', 'ESSENCE'))");
        DB::statement("alter table parc.vehicules add constraint vehicules_statut_valide
            check (statut in ('DISPONIBLE', 'EN_MISSION', 'EN_ENTRETIEN', 'IMMOBILISE', 'REFORME'))");
        DB::statement('alter table parc.vehicules add constraint vehicules_km_positif check (kilometrage >= 0)');

        Schema::create('parc.chauffeurs', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('matricule', 20)->unique();
            $t->string('nom', 150);
            $t->string('telephone', 40)->nullable();
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');
            $t->string('numero_permis', 40)->nullable();
            $t->string('categories_permis', 20)->nullable();                    // B, C, D…
            $t->date('date_expiration_permis')->nullable();
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });

        // Assurance, visite technique, carte grise, vignette… Un document se remplace par un nouveau (historique gardé).
        Schema::create('parc.documents', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('vehicule_id')->index()->constrained('parc.vehicules');
            $t->string('type_document', 20);                                    // ASSURANCE | VISITE_TECHNIQUE | CARTE_GRISE | VIGNETTE | AUTRE
            $t->string('numero', 60)->nullable();
            $t->string('organisme', 150)->nullable();
            $t->date('date_debut')->nullable();
            $t->date('date_expiration')->nullable();
            $t->decimal('cout', 14, 2)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.documents add constraint documents_type_valide
            check (type_document in ('ASSURANCE', 'VISITE_TECHNIQUE', 'CARTE_GRISE', 'VIGNETTE', 'AUTRE'))");

        Schema::create('parc.compteurs', function (Blueprint $t) {
            $t->string('type_numero', 4);                                       // MIS | ENT
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['type_numero', 'site_id', 'annee']);
        });

        Schema::create('parc.missions', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                 // MIS-PN-26-00012
            $t->foreignUuid('vehicule_id')->index()->constrained('parc.vehicules');
            $t->foreignUuid('chauffeur_id')->index()->constrained('parc.chauffeurs');
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->string('objet', 250);
            $t->string('destination', 150);
            $t->timestampTz('depart_le');
            $t->integer('km_depart');
            $t->timestampTz('retour_le')->nullable();
            $t->integer('km_retour')->nullable();
            $t->string('statut', 10)->default('OUVERTE');                       // OUVERTE | CLOTUREE | ANNULEE
            $t->text('commentaire')->nullable();
            $t->string('motif_annulation', 250)->nullable();
            $t->foreignUuid('ouverte_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('cloturee_par')->nullable()->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.missions add constraint missions_statut_valide check (statut in ('OUVERTE', 'CLOTUREE', 'ANNULEE'))");
        DB::statement('alter table parc.missions add constraint missions_km_coherent check (km_retour is null or km_retour >= km_depart)');
        // Un véhicule, un chauffeur : une seule mission ouverte à la fois
        DB::statement("create unique index missions_vehicule_ouverte on parc.missions (vehicule_id) where statut = 'OUVERTE'");
        DB::statement("create unique index missions_chauffeur_ouverte on parc.missions (chauffeur_id) where statut = 'OUVERTE'");

        Schema::create('parc.pleins', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('vehicule_id')->index()->constrained('parc.vehicules');
            $t->foreignUuid('chauffeur_id')->nullable()->constrained('parc.chauffeurs');
            $t->foreignUuid('mission_id')->nullable()->constrained('parc.missions');
            $t->date('date_plein');
            $t->integer('kilometrage');
            $t->decimal('litres', 8, 2);
            $t->decimal('montant', 14, 2);
            $t->string('station', 150)->nullable();
            $t->string('numero_ticket', 60)->nullable();                         // bon ou ticket de carburant
            $t->decimal('consommation', 6, 2)->nullable();                       // L/100 km depuis le plein précédent
            $t->text('anomalies')->nullable();                                   // motifs de suspicion, détectés à la saisie
            $t->boolean('annule')->default(false);
            $t->string('motif_annulation', 250)->nullable();
            $t->foreignUuid('saisi_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
            $t->index(['vehicule_id', 'kilometrage']);
        });
        DB::statement('alter table parc.pleins add constraint pleins_valeurs_positives check (litres > 0 and montant >= 0 and kilometrage >= 0)');

        Schema::create('parc.entretiens', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                 // ENT-PN-26-00003
            $t->foreignUuid('vehicule_id')->index()->constrained('parc.vehicules');
            $t->string('type_entretien', 12);                                   // VIDANGE | REVISION | PNEUS | REPARATION | AUTRE
            $t->string('description', 500);
            $t->string('garage', 150)->nullable();
            $t->date('date_debut');
            $t->date('date_fin')->nullable();
            $t->integer('kilometrage');
            $t->decimal('cout_main_oeuvre', 14, 2)->nullable();
            $t->decimal('cout_pieces_externes', 14, 2)->nullable();             // pièces achetées hors magasin
            $t->string('bon_sortie', 40)->nullable();                           // pièces sorties du magasin (numéro du BS)
            $t->integer('prochain_km')->nullable();
            $t->date('prochaine_date')->nullable();
            $t->string('statut', 10)->default('EN_COURS');                      // EN_COURS | TERMINE
            $t->foreignUuid('ouvert_par')->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });
        DB::statement("alter table parc.entretiens add constraint entretiens_type_valide
            check (type_entretien in ('VIDANGE', 'REVISION', 'PNEUS', 'REPARATION', 'AUTRE'))");
        DB::statement("alter table parc.entretiens add constraint entretiens_statut_valide check (statut in ('EN_COURS', 'TERMINE'))");

        DB::unprepared(<<<'SQL'
            -- Le compteur kilométrique ne recule jamais.
            create or replace function parc.km_ne_recule_pas() returns trigger language plpgsql as $$
            begin
                if new.kilometrage < old.kilometrage then
                    raise exception 'Le kilométrage du véhicule % ne peut pas reculer (% km -> % km).', old.immatriculation,
                        old.kilometrage, new.kilometrage;
                end if;
                return new;
            end
            $$;
            create trigger km_ne_recule_pas before update on parc.vehicules for each row execute function parc.km_ne_recule_pas();

            -- Un plein ne se modifie pas : on peut seulement l'annuler, une fois, avec un motif.
            create or replace function parc.pleins_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un plein ne s''efface pas : annulez-le.';
                end if;
                if old.annule or (to_jsonb(new) - array['annule', 'motif_annulation']) is distinct from
                                  (to_jsonb(old) - array['annule', 'motif_annulation']) then
                    raise exception 'Un plein ne se modifie pas : annulez-le et ressaisissez-le.';
                end if;
                return new;
            end
            $$;
            create trigger pleins_immuables before update or delete on parc.pleins for each row execute function parc.pleins_immuables();

            -- Une mission close ou annulée ne change plus ; aucune ne s'efface.
            create or replace function parc.missions_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une mission ne s''efface pas : annulez-la.';
                end if;
                if old.statut <> 'OUVERTE' then
                    raise exception 'La mission % est close : elle ne se modifie plus.', old.numero;
                end if;
                return new;
            end
            $$;
            create trigger missions_immuables before update or delete on parc.missions for each row execute function parc.missions_immuables();

            create or replace function parc.compteurs_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (new.type_numero, new.site_id, new.annee) is distinct from (old.type_numero, old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_immuables before update or delete on parc.compteurs for each row execute function parc.compteurs_immuables();
            create trigger vidage_interdit before truncate on parc.pleins for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on parc.missions for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on parc.compteurs for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        foreach (['entretiens', 'pleins', 'missions', 'compteurs', 'documents', 'chauffeurs', 'vehicules'] as $table) {
            Schema::dropIfExists("parc.{$table}");
        }
        DB::unprepared(<<<'SQL'
            drop function if exists parc.km_ne_recule_pas();
            drop function if exists parc.pleins_immuables();
            drop function if exists parc.missions_immuables();
            drop function if exists parc.compteurs_immuables();
            SQL);
    }
};
