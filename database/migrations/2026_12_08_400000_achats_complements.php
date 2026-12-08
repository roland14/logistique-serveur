<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Achats complets :
 *  - demandes d'achat (DA) : le besoin, approuvé par une autre personne, puis transformé en bon de commande ;
 *  - consultations de fournisseurs (CF) : plusieurs devis pour le même besoin, comparés, puis attribués ;
 *  - retours fournisseur (RF) : matériel renvoyé (non conforme, abîmé, erreur, garantie) et suite donnée
 *    (avoir, remplacement, réparation) ;
 *  - évaluations des fournisseurs (qualité, délai, prix, service), qui s'ajoutent aux mesures automatiques.
 * Rien ne s'efface ; un document clos ne se modifie plus.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Numéros sans trou par type de document, site et année (DA, CF, RF)
        Schema::create('achats.compteurs_documents', function (Blueprint $t) {
            $t->string('type_document', 4);
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['type_document', 'site_id', 'annee']);
        });

        // ------------------------------------------------------------ demandes d'achat
        Schema::create('achats.demandes_achat', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                         // DA-BZV-26-00004
            $t->foreignUuid('site_id')->constrained('socle.sites');    // magasin à approvisionner
            $t->foreignUuid('direction_id')->nullable()->constrained('socle.directions');
            $t->string('objet', 250);
            $t->text('justification')->nullable();
            $t->string('priorite', 10)->default('NORMALE');            // NORMALE | URGENTE
            $t->date('date_demande');
            $t->date('date_besoin')->nullable();
            $t->string('statut', 12)->default('SOUMISE');              // SOUMISE | APPROUVEE | REJETEE | COMMANDEE | ANNULEE
            $t->foreignUuid('saisie_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('traitee_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('traitee_le')->nullable();
            $t->string('commentaire_traitement', 250)->nullable();
            $t->foreignUuid('commande_id')->nullable()->constrained('achats.commandes');
            $t->string('motif_annulation', 250)->nullable();
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
        });
        DB::statement("alter table achats.demandes_achat add constraint da_statut_valide
            check (statut in ('SOUMISE', 'APPROUVEE', 'REJETEE', 'COMMANDEE', 'ANNULEE'))");
        DB::statement("alter table achats.demandes_achat add constraint da_priorite_valide check (priorite in ('NORMALE', 'URGENTE'))");

        Schema::create('achats.demandes_achat_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('demande_achat_id')->index()->constrained('achats.demandes_achat');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite', 14, 3);
            $t->decimal('prix_estime', 16, 2)->nullable();
            $t->string('commentaire', 250)->nullable();
            $t->unique(['demande_achat_id', 'ligne']);
        });
        DB::statement('alter table achats.demandes_achat_lignes add constraint da_lignes_positives
            check (quantite > 0 and (prix_estime is null or prix_estime >= 0))');

        // ------------------------------------------------------------ consultations et devis
        Schema::create('achats.consultations', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                         // CF-BZV-26-00002
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('demande_achat_id')->nullable()->index()->constrained('achats.demandes_achat');
            $t->string('objet', 250);
            $t->date('date_consultation');
            $t->date('date_limite')->nullable();                        // date limite de remise des devis
            $t->string('statut', 10)->default('OUVERTE');              // OUVERTE | ATTRIBUEE | ANNULEE
            $t->foreignUuid('devis_retenu_id')->nullable();
            $t->string('motif_choix', 500)->nullable();                 // obligatoire si l'offre retenue n'est pas la moins chère
            $t->foreignUuid('commande_id')->nullable()->constrained('achats.commandes');
            $t->foreignUuid('saisie_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('attribuee_par')->nullable()->constrained('socle.utilisateurs');
            $t->string('motif_annulation', 250)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement("alter table achats.consultations add constraint cf_statut_valide check (statut in ('OUVERTE', 'ATTRIBUEE', 'ANNULEE'))");

        Schema::create('achats.consultation_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('consultation_id')->index()->constrained('achats.consultations');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite', 14, 3);
            $t->unique(['consultation_id', 'ligne']);
        });
        DB::statement('alter table achats.consultation_lignes add constraint cf_lignes_positives check (quantite > 0)');

        Schema::create('achats.devis', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('consultation_id')->index()->constrained('achats.consultations');
            $t->foreignUuid('fournisseur_id')->constrained('achats.fournisseurs');
            $t->string('reference', 60)->nullable();                    // numéro de la proforma
            $t->date('date_devis');
            $t->date('date_validite')->nullable();
            $t->integer('delai_jours')->nullable();                     // délai de livraison annoncé
            $t->string('devise', 3)->default('XAF');
            $t->string('conditions', 500)->nullable();                  // paiement, garantie, transport…
            $t->foreignUuid('saisi_par')->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
            $t->unique(['consultation_id', 'fournisseur_id']);
        });
        DB::statement('alter table achats.consultations add constraint consultations_devis_retenu
            foreign key (devis_retenu_id) references achats.devis (id)');

        Schema::create('achats.devis_lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('devis_id')->index()->constrained('achats.devis')->cascadeOnDelete();
            $t->foreignUuid('consultation_ligne_id')->constrained('achats.consultation_lignes');
            $t->decimal('prix_unitaire', 16, 2);
            $t->unique(['devis_id', 'consultation_ligne_id']);
        });
        DB::statement('alter table achats.devis_lignes add constraint devis_prix_positif check (prix_unitaire >= 0)');

        // ------------------------------------------------------------ retours fournisseur
        Schema::create('achats.retours', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                         // RF-BZV-26-00001
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('fournisseur_id')->index()->constrained('achats.fournisseurs');
            $t->foreignUuid('commande_id')->nullable()->index()->constrained('achats.commandes');
            $t->string('motif', 20);                                    // NON_CONFORME | ENDOMMAGE | ERREUR_LIVRAISON | GARANTIE | AUTRE
            $t->text('description')->nullable();
            $t->date('date_retour');
            $t->foreignUuid('piece_sortie_id')->constrained('stock.pieces');   // bon de sortie « retour au fournisseur »
            $t->string('statut', 12)->default('EN_ATTENTE');           // EN_ATTENTE | REGLE
            $t->string('reglement', 14)->nullable();                    // AVOIR | REMPLACEMENT | REPARATION | SANS_SUITE
            $t->string('reference_reglement', 60)->nullable();          // numéro d'avoir, BL de remplacement…
            $t->decimal('montant_avoir', 16, 2)->nullable();
            $t->foreignUuid('piece_entree_id')->nullable()->constrained('stock.pieces');  // remplacement ou réparation reçus
            $t->string('commentaire_reglement', 500)->nullable();
            $t->foreignUuid('saisi_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('regle_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('regle_le')->nullable();
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
        });
        DB::statement("alter table achats.retours add constraint retours_valeurs_valides check (
            motif in ('NON_CONFORME', 'ENDOMMAGE', 'ERREUR_LIVRAISON', 'GARANTIE', 'AUTRE')
            and statut in ('EN_ATTENTE', 'REGLE')
            and (reglement is null or reglement in ('AVOIR', 'REMPLACEMENT', 'REPARATION', 'SANS_SUITE'))
            and (statut = 'EN_ATTENTE') = (reglement is null))");

        // ------------------------------------------------------------ évaluations des fournisseurs
        Schema::create('achats.evaluations', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('fournisseur_id')->index()->constrained('achats.fournisseurs');
            $t->foreignUuid('commande_id')->nullable()->constrained('achats.commandes');
            $t->smallInteger('qualite');
            $t->smallInteger('delai');
            $t->smallInteger('prix');
            $t->smallInteger('service');
            $t->string('commentaire', 500)->nullable();
            $t->foreignUuid('evalue_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
            $t->unique(['commande_id', 'evalue_par']);                 // une évaluation par personne et par commande
        });
        DB::statement('alter table achats.evaluations add constraint evaluations_notes_valides
            check (qualite between 1 and 5 and delai between 1 and 5 and prix between 1 and 5 and service between 1 and 5)');

        // ------------------------------------------------------------ immuabilité
        DB::unprepared(<<<'SQL'
            create or replace function achats.documents_clos() returns trigger language plpgsql as $$
            declare clos text[] := tg_argv;
            begin
                if tg_op = 'DELETE' then
                    raise exception '% ne s''efface pas : annulez-le.', old.numero;
                end if;
                if old.statut = any(clos) then
                    raise exception '% est clos : il ne se modifie plus.', old.numero;
                end if;
                if (to_jsonb(new) ->> 'numero', to_jsonb(new) ->> 'site_id') is distinct from (to_jsonb(old) ->> 'numero', to_jsonb(old) ->> 'site_id') then
                    raise exception 'Le numéro et le site d''un document ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger demandes_achat_immuables before update or delete on achats.demandes_achat
                for each row execute function achats.documents_clos('REJETEE', 'COMMANDEE', 'ANNULEE');
            create trigger consultations_immuables before update or delete on achats.consultations
                for each row execute function achats.documents_clos('ATTRIBUEE', 'ANNULEE');
            create trigger retours_immuables before update or delete on achats.retours
                for each row execute function achats.documents_clos('REGLE');

            create trigger demandes_achat_lignes_ajout before update or delete or truncate on achats.demandes_achat_lignes
                for each statement execute function achats.ajout_seulement();
            create trigger consultation_lignes_ajout before update or delete or truncate on achats.consultation_lignes
                for each statement execute function achats.ajout_seulement();
            create trigger evaluations_ajout before update or delete or truncate on achats.evaluations
                for each statement execute function achats.ajout_seulement();

            -- Un devis (et ses prix) se remplace tant que la consultation est ouverte ; ensuite il est figé.
            create or replace function achats.devis_figes() returns trigger language plpgsql as $$
            begin
                if (select c.statut from achats.consultations c where c.id = old.consultation_id) <> 'OUVERTE' then
                    raise exception 'La consultation est close : ses devis ne changent plus.';
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end
            $$;
            create trigger devis_figes before update or delete on achats.devis
                for each row execute function achats.devis_figes();

            create or replace function achats.devis_lignes_figees() returns trigger language plpgsql as $$
            begin
                if (select c.statut from achats.devis d join achats.consultations c on c.id = d.consultation_id
                     where d.id = old.devis_id) <> 'OUVERTE' then
                    raise exception 'La consultation est close : ses devis ne changent plus.';
                end if;
                if tg_op = 'DELETE' then
                    return old;
                end if;
                return new;
            end
            $$;
            create trigger devis_lignes_figees before update or delete on achats.devis_lignes
                for each row execute function achats.devis_lignes_figees();

            create or replace function achats.compteurs_documents_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (new.type_document, new.site_id, new.annee) is distinct from (old.type_document, old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_documents_immuables before update or delete on achats.compteurs_documents
                for each row execute function achats.compteurs_documents_immuables();
            SQL);

        foreach (['compteurs_documents', 'demandes_achat', 'demandes_achat_lignes', 'consultations', 'consultation_lignes', 'devis',
                  'devis_lignes', 'retours', 'evaluations'] as $table) {
            DB::statement("create trigger vidage_interdit before truncate on achats.{$table} for each statement execute function stock.vidage_interdit()");
        }
    }

    public function down(): void
    {
        DB::statement('alter table if exists achats.consultations drop constraint if exists consultations_devis_retenu');
        foreach (['evaluations', 'retours', 'devis_lignes', 'devis', 'consultation_lignes', 'consultations', 'demandes_achat_lignes',
                  'demandes_achat', 'compteurs_documents'] as $table) {
            Schema::dropIfExists("achats.{$table}");
        }
        foreach (['documents_clos()', 'devis_figes()', 'devis_lignes_figees()', 'compteurs_documents_immuables()'] as $fonction) {
            DB::statement("drop function if exists achats.{$fonction}");
        }
    }
};
