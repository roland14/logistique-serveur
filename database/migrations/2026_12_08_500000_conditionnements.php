<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Conditionnements : un article peut s'acheter, se recevoir ou se sortir par carton, rouleau, palette… Chaque
 * conditionnement dit combien d'unités de base il contient (CARTON = 12 U, TOURET = 2 000 M). Le stock reste tenu
 * en unité de base : le conditionnement ne sert qu'à saisir plus vite (10 cartons = 120 U) et à lire les codes-barres
 * des cartons. Le contenu d'un conditionnement ne change jamais (sinon l'historique serait faux) : on en crée un autre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue.conditionnements', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->string('code', 20);                                     // CARTON, CARTON-12, PALETTE, TOURET…
            $t->string('libelle', 80)->nullable();
            $t->decimal('quantite', 14, 3);                             // unités de base par conditionnement
            $t->string('code_barres', 60)->nullable()->unique();        // EAN / ITF-14 imprimé sur le carton
            $t->boolean('par_defaut')->default(false);                  // proposé en premier (achats, étiquettes)
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
            $t->unique(['article_id', 'code']);
        });
        DB::statement('alter table catalogue.conditionnements add constraint conditionnements_quantite_positive check (quantite > 0)');
        DB::statement('create unique index conditionnements_un_par_defaut on catalogue.conditionnements (article_id) where par_defaut and actif');

        DB::unprepared(<<<'SQL'
            create or replace function catalogue.conditionnements_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un conditionnement ne s''efface pas : désactivez-le.';
                end if;
                if (new.article_id, new.code, new.quantite) is distinct from (old.article_id, old.code, old.quantite) then
                    raise exception 'L''article, le code et le contenu d''un conditionnement ne changent pas : créez-en un autre.';
                end if;
                return new;
            end
            $$;
            create trigger conditionnements_immuables before update or delete on catalogue.conditionnements
                for each row execute function catalogue.conditionnements_immuables();
            create trigger vidage_interdit before truncate on catalogue.conditionnements
                for each statement execute function stock.vidage_interdit();
            SQL);

        // Bons de commande : on garde la saisie « 10 CARTON de 12 » pour l'imprimer telle que le fournisseur la lit.
        Schema::table('achats.lignes', function (Blueprint $t) {
            $t->foreignUuid('conditionnement_id')->nullable()->constrained('catalogue.conditionnements');
            $t->decimal('nombre_conditionnements', 14, 3)->nullable();
            $t->decimal('quantite_par_conditionnement', 14, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('achats.lignes', function (Blueprint $t) {
            $t->dropConstrainedForeignId('conditionnement_id');
            $t->dropColumn(['nombre_conditionnements', 'quantite_par_conditionnement']);
        });
        Schema::dropIfExists('catalogue.conditionnements');
        DB::statement('drop function if exists catalogue.conditionnements_immuables()');
    }
};
