<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Garanties et contrats :
 *  - durée de garantie par article (ex. ONT : 24 mois) : chaque appareil reçu d'un fournisseur reçoit automatiquement
 *    sa garantie (du jour de réception à la fin) ; on peut aussi saisir une garantie à la main (extension…) ;
 *  - contrats (maintenance, location, support, assurance…) : échéance, préavis, reconduction, résiliation,
 *    lieux couverts ; une alerte part avant la date limite de préavis et avant l'échéance.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipements.durees_garantie', function (Blueprint $t) {
            $t->foreignUuid('article_id')->primary()->constrained('catalogue.articles');
            $t->smallInteger('mois');
            $t->string('conditions', 500)->nullable();
            $t->colonnesSuivi();
        });
        DB::statement('alter table equipements.durees_garantie add constraint durees_garantie_mois check (mois between 1 and 240)');

        Schema::create('equipements.garanties', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('serie_id')->index()->constrained('stock.series');
            $t->string('type_garantie', 12);                                    // CONSTRUCTEUR | FOURNISSEUR | EXTENSION
            $t->foreignUuid('fournisseur_id')->nullable()->constrained('achats.fournisseurs');
            $t->date('date_debut');
            $t->date('date_fin');
            $t->string('reference', 60)->nullable();                            // certificat, contrat d'extension…
            $t->string('conditions', 500)->nullable();
            $t->string('origine', 10);                                          // RECEPTION | MANUELLE
            $t->foreignUuid('piece_id')->nullable()->constrained('stock.pieces');   // bon d'entrée qui l'a ouverte
            $t->foreignUuid('cree_par')->nullable()->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
            $t->boolean('annulee')->default(false);
            $t->string('motif_annulation', 250)->nullable();
            $t->unique(['serie_id', 'type_garantie', 'date_debut']);
        });
        DB::statement("alter table equipements.garanties add constraint garanties_valeurs_valides check (
            type_garantie in ('CONSTRUCTEUR', 'FOURNISSEUR', 'EXTENSION') and origine in ('RECEPTION', 'MANUELLE') and date_fin >= date_debut)");

        Schema::create('equipements.contrats', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('numero', 40)->unique();                                  // CT-BZV-26-00001
            $t->string('reference', 60)->nullable();                            // numéro du contrat chez le prestataire
            $t->string('objet', 250);
            $t->string('type_contrat', 12);                                     // MAINTENANCE | LOCATION | SUPPORT | ASSURANCE | AUTRE
            $t->foreignUuid('fournisseur_id')->constrained('achats.fournisseurs');
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->date('date_debut');
            $t->date('date_fin');
            $t->smallInteger('preavis_jours')->default(0);                      // délai pour résilier avant l'échéance
            $t->boolean('reconduction_tacite')->default(false);
            $t->decimal('montant_annuel', 16, 2)->nullable();
            $t->string('devise', 3)->default('XAF');
            $t->foreignUuid('responsable_id')->nullable()->constrained('socle.utilisateurs');
            $t->string('statut', 10)->default('ACTIF');                         // ACTIF | RESILIE
            $t->date('date_resiliation')->nullable();
            $t->string('motif_resiliation', 250)->nullable();
            $t->text('commentaire')->nullable();
            $t->foreignUuid('cree_par')->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });
        DB::statement("alter table equipements.contrats add constraint contrats_valeurs_valides check (
            type_contrat in ('MAINTENANCE', 'LOCATION', 'SUPPORT', 'ASSURANCE', 'AUTRE') and statut in ('ACTIF', 'RESILIE')
            and date_fin >= date_debut and preavis_jours between 0 and 365)");

        Schema::create('equipements.contrats_lieux', function (Blueprint $t) {
            $t->foreignUuid('contrat_id')->constrained('equipements.contrats');
            $t->foreignUuid('lieu_id')->constrained('equipements.lieux');
            $t->primary(['contrat_id', 'lieu_id']);
        });

        DB::unprepared(<<<'SQL'
            create or replace function equipements.garanties_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une garantie ne s''efface pas : annulez-la avec un motif.';
                end if;
                if old.annulee or (to_jsonb(new) - array['annulee', 'motif_annulation']) is distinct from
                                  (to_jsonb(old) - array['annulee', 'motif_annulation']) then
                    raise exception 'Une garantie ne se modifie pas : annulez-la et saisissez la bonne.';
                end if;
                return new;
            end
            $$;
            create trigger garanties_immuables before update or delete on equipements.garanties
                for each row execute function equipements.garanties_immuables();

            create or replace function equipements.contrats_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un contrat ne s''efface pas : résiliez-le.';
                end if;
                if old.statut = 'RESILIE' then
                    raise exception 'Le contrat % est résilié : il ne se modifie plus.', old.numero;
                end if;
                if (new.numero, new.fournisseur_id, new.date_debut, new.cree_par) is distinct from (old.numero, old.fournisseur_id, old.date_debut, old.cree_par) then
                    raise exception 'Le numéro, le prestataire et la date de début d''un contrat ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger contrats_immuables before update or delete on equipements.contrats
                for each row execute function equipements.contrats_immuables();
            SQL);
        foreach (['garanties', 'contrats', 'contrats_lieux', 'durees_garantie'] as $table) {
            DB::statement("create trigger vidage_interdit before truncate on equipements.{$table} for each statement execute function stock.vidage_interdit()");
        }
    }

    public function down(): void
    {
        foreach (['contrats_lieux', 'contrats', 'garanties', 'durees_garantie'] as $table) {
            Schema::dropIfExists("equipements.{$table}");
        }
        DB::statement('drop function if exists equipements.garanties_immuables()');
        DB::statement('drop function if exists equipements.contrats_immuables()');
    }
};
