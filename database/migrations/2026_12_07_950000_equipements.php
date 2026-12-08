<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Équipements installés : où est posé chaque appareil numéroté sorti du magasin.
 *  - lieux : sites techniques (pylônes, centraux, shelters), clients, agences… rattachés à un site logistique ;
 *  - poses : un appareil (numéro de série) posé sur un lieu, depuis une date ; puis déposé (panne, remplacement,
 *    résiliation), avec retour éventuel au magasin par un bon d'entrée « matériel récupéré ».
 * Un appareil n'est posé qu'à un endroit à la fois ; l'historique des poses ne se réécrit pas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('equipements.lieux', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 30)->unique();
            $t->string('nom', 150);
            $t->string('type_lieu', 16);                                        // SITE_TECHNIQUE | CLIENT | AGENCE | AUTRE
            $t->foreignUuid('site_id')->index()->constrained('socle.sites');     // site logistique responsable
            $t->string('adresse', 250)->nullable();
            $t->string('client', 150)->nullable();                              // nom du client (type CLIENT)
            $t->string('reference_contrat', 60)->nullable();
            $t->decimal('latitude', 9, 6)->nullable();
            $t->decimal('longitude', 9, 6)->nullable();
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });
        DB::statement("alter table equipements.lieux add constraint lieux_type_valide
            check (type_lieu in ('SITE_TECHNIQUE', 'CLIENT', 'AGENCE', 'AUTRE'))");

        Schema::create('equipements.poses', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('serie_id')->index()->constrained('stock.series');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->foreignUuid('lieu_id')->index()->constrained('equipements.lieux');
            $t->date('date_pose');
            $t->foreignUuid('piece_sortie_id')->nullable()->constrained('stock.pieces');   // bon de sortie de l'appareil
            $t->string('statut', 10)->default('EN_SERVICE');                     // EN_SERVICE | DEPOSE
            $t->date('date_depose')->nullable();
            $t->string('motif_depose', 12)->nullable();                         // PANNE | REMPLACEMENT | RESILIATION | AUTRE
            $t->string('etat_retour', 10)->nullable();                          // BON | DEFECTUEUX | HS
            $t->foreignUuid('piece_retour_id')->nullable()->constrained('stock.pieces');   // bon d'entrée du retour
            $t->uuid('remplacee_par_id')->nullable();
            $t->text('commentaire')->nullable();
            $t->text('commentaire_depose')->nullable();
            $t->foreignUuid('posee_par')->constrained('socle.utilisateurs');
            $t->foreignUuid('deposee_par')->nullable()->constrained('socle.utilisateurs');
            $t->colonnesSuivi();
        });
        Schema::table('equipements.poses', function (Blueprint $t) {
            $t->foreign('remplacee_par_id')->references('id')->on('equipements.poses');
        });
        DB::statement("create unique index poses_une_seule_en_service on equipements.poses (serie_id) where statut = 'EN_SERVICE'");
        DB::statement("alter table equipements.poses add constraint poses_statut_valide check (statut in ('EN_SERVICE', 'DEPOSE'))");
        DB::statement("alter table equipements.poses add constraint poses_motif_valide
            check (motif_depose is null or motif_depose in ('PANNE', 'REMPLACEMENT', 'RESILIATION', 'AUTRE'))");
        DB::statement("alter table equipements.poses add constraint poses_etat_valide
            check (etat_retour is null or etat_retour in ('BON', 'DEFECTUEUX', 'HS'))");
        DB::statement('alter table equipements.poses add constraint poses_dates_coherentes check (date_depose is null or date_depose >= date_pose)');

        DB::unprepared(<<<'SQL'
            -- Une pose ne change qu'une fois : quand l'appareil est déposé. Rien ne s'efface.
            create or replace function equipements.poses_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une pose ne s''efface pas : l''historique des équipements est gardé.';
                end if;
                if old.statut <> 'EN_SERVICE' then
                    raise exception 'Cette pose est terminée : elle ne se modifie plus.';
                end if;
                if (new.serie_id, new.article_id, new.lieu_id, new.date_pose, new.posee_par)
                   is distinct from (old.serie_id, old.article_id, old.lieu_id, old.date_pose, old.posee_par) then
                    raise exception 'L''appareil, le lieu, la date et l''auteur d''une pose ne changent pas.';
                end if;
                return new;
            end
            $$;
            create trigger poses_immuables before update or delete on equipements.poses
                for each row execute function equipements.poses_immuables();
            create trigger vidage_interdit before truncate on equipements.poses for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('equipements.poses');
        Schema::dropIfExists('equipements.lieux');
        DB::statement('drop function if exists equipements.poses_immuables()');
    }
};
