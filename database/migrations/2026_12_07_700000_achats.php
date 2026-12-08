<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Achats : fournisseurs, bons de commande, réceptions.
 * Cycle d'un bon de commande : saisie (SAISIE) -> validation par une autre personne (VALIDEE) -> réceptions en une ou
 * plusieurs fois, chacune créant un bon d'entrée en stock -> clôture du reliquat (CLOTUREE). Annulation tant que rien
 * n'est reçu. Les quantités reçues se lisent dans les bons d'entrée encore valides.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('achats.fournisseurs', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 20)->unique();
            $t->string('nom', 150);
            $t->string('nif', 40)->nullable();                         // numéro d'identification fiscale
            $t->string('telephone', 40)->nullable();
            $t->string('email', 150)->nullable();
            $t->string('adresse', 250)->nullable();
            $t->string('contact', 150)->nullable();
            $t->integer('delai_jours')->nullable();                    // délai de livraison habituel
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });

        Schema::create('achats.compteurs', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->integer('annee');
            $t->integer('dernier_numero');
            $t->primary(['site_id', 'annee']);
        });

        Schema::create('achats.commandes', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                        // BC-BZV-MAG-26-00007
            $t->foreignUuid('site_id')->constrained('socle.sites');   // magasin de livraison
            $t->foreignUuid('fournisseur_id')->index()->constrained('achats.fournisseurs');
            $t->string('objet', 250);
            $t->date('date_commande');
            $t->date('date_livraison_prevue')->nullable();
            $t->string('devise', 3)->default('XAF');
            $t->string('reference_fournisseur', 60)->nullable();       // proforma, devis…
            $t->string('statut', 10)->default('SAISIE');               // SAISIE | VALIDEE | CLOTUREE | ANNULEE
            $t->text('commentaire')->nullable();
            $t->foreignUuid('saisie_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('validee_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('validee_le')->nullable();
            $t->foreignUuid('cloturee_par')->nullable()->constrained('socle.utilisateurs');
            $t->string('motif_cloture', 250)->nullable();
            $t->colonnesSuivi();
            $t->index(['site_id', 'statut']);
        });
        DB::statement("alter table achats.commandes add constraint commandes_statut_valide
            check (statut in ('SAISIE', 'VALIDEE', 'CLOTUREE', 'ANNULEE'))");

        Schema::create('achats.lignes', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('commande_id')->index()->constrained('achats.commandes');
            $t->integer('ligne');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite', 14, 3);
            $t->decimal('prix_unitaire', 16, 2)->default(0);
            $t->string('commentaire', 250)->nullable();
            $t->unique(['commande_id', 'ligne']);
        });
        DB::statement('alter table achats.lignes add constraint lignes_valeurs_positives check (quantite > 0 and prix_unitaire >= 0)');

        Schema::create('achats.receptions', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('ligne_id')->index()->constrained('achats.lignes');
            $t->foreignUuid('piece_id')->index()->constrained('stock.pieces');
            $t->decimal('quantite', 14, 3);
            $t->timestampTz('cree_le')->useCurrent();
        });
        DB::statement('alter table achats.receptions add constraint receptions_quantite_positive check (quantite > 0)');

        DB::unprepared(<<<'SQL'
            create or replace function achats.commandes_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un bon de commande ne s''efface pas : annulez-le.';
                end if;
                if old.statut in ('CLOTUREE', 'ANNULEE') then
                    raise exception 'Le bon de commande % est clos : il ne se modifie plus.', old.numero;
                end if;
                if old.statut = 'VALIDEE' and (new.fournisseur_id, new.site_id, new.devise)
                   is distinct from (old.fournisseur_id, old.site_id, old.devise) then
                    raise exception 'Le bon de commande % est validé : fournisseur, magasin et devise ne changent plus.', old.numero;
                end if;
                if (new.numero, new.saisie_par, new.date_commande) is distinct from (old.numero, old.saisie_par, old.date_commande) then
                    raise exception 'Le numéro, l''auteur et la date d''un bon de commande ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger commandes_immuables before update or delete on achats.commandes
                for each row execute function achats.commandes_immuables();

            -- Les lignes ne changent que tant que le bon n'est pas validé.
            create or replace function achats.lignes_immuables() returns trigger language plpgsql as $$
            declare statut_commande text;
            begin
                if tg_op = 'DELETE' then
                    select statut into statut_commande from achats.commandes where id = old.commande_id;
                    if statut_commande <> 'SAISIE' then
                        raise exception 'Ce bon de commande est validé : ses lignes ne s''effacent plus.';
                    end if;
                    return old;
                end if;
                select statut into statut_commande from achats.commandes where id = new.commande_id;
                if statut_commande <> 'SAISIE' then
                    raise exception 'Ce bon de commande est validé : ses lignes ne se modifient plus.';
                end if;
                return new;
            end
            $$;
            create trigger lignes_immuables before insert or update or delete on achats.lignes
                for each row execute function achats.lignes_immuables();

            create or replace function achats.ajout_seulement() returns trigger language plpgsql as $$
            begin
                raise exception 'La table %.% ne s''écrit qu''en ajout.', tg_table_schema, tg_table_name;
            end
            $$;
            create trigger receptions_immuables before update or delete or truncate on achats.receptions
                for each statement execute function achats.ajout_seulement();

            create or replace function achats.compteurs_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' or (new.site_id, new.annee) is distinct from (old.site_id, old.annee)
                   or new.dernier_numero <> old.dernier_numero + 1 then
                    raise exception 'Un compteur de numéros n''avance que d''un numéro à la fois.';
                end if;
                return new;
            end
            $$;
            create trigger compteurs_immuables before update or delete on achats.compteurs
                for each row execute function achats.compteurs_immuables();
            create trigger vidage_interdit before truncate on achats.commandes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on achats.lignes for each statement execute function stock.vidage_interdit();
            create trigger vidage_interdit before truncate on achats.compteurs for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        foreach (['receptions', 'lignes', 'commandes', 'compteurs', 'fournisseurs'] as $table) {
            Schema::dropIfExists("achats.{$table}");
        }
        DB::unprepared(<<<'SQL'
            drop function if exists achats.commandes_immuables();
            drop function if exists achats.lignes_immuables();
            drop function if exists achats.ajout_seulement();
            drop function if exists achats.compteurs_immuables();
            SQL);
    }
};
