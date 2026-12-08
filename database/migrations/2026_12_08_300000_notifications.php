<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notifications : ce que chacun doit savoir ou faire (demande à approuver, transfert qui arrive, bon de commande
 * à valider, stock sous le minimum, lots qui périment…). Une notification ne change plus après sa création :
 * on peut seulement la marquer lue (et noter qu'elle est partie par courriel). Les plus anciennes déjà lues sont purgées.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create schema if not exists notifications');

        Schema::create('notifications.notifications', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('utilisateur_id')->constrained('socle.utilisateurs');
            $t->string('type', 40);                                     // DEMANDE_A_APPROUVER, TRANSFERT_EN_ROUTE, STOCK_SOUS_MINIMUM…
            $t->string('niveau', 10)->default('INFO');                  // INFO | ALERTE | URGENT
            $t->string('titre', 200);
            $t->text('message')->nullable();
            $t->string('entite', 40)->nullable();                       // objet concerné, pour ouvrir le bon écran
            $t->string('entite_id', 60)->nullable();
            $t->foreignUuid('site_id')->nullable()->constrained('socle.sites');
            $t->string('cle', 150)->nullable();                         // évite d'envoyer deux fois la même alerte
            $t->timestampTz('cree_le')->useCurrent();
            $t->timestampTz('lue_le')->nullable();
            $t->timestampTz('courriel_le')->nullable();
            $t->index(['utilisateur_id', 'lue_le']);
            $t->index('cree_le');
        });
        DB::statement("alter table notifications.notifications add constraint notifications_niveau_valide
            check (niveau in ('INFO', 'ALERTE', 'URGENT'))");
        DB::statement('create unique index notifications_cle_unique on notifications.notifications (utilisateur_id, cle) where cle is not null');

        DB::unprepared(<<<'SQL'
            create or replace function notifications.contenu_immuable() returns trigger language plpgsql as $$
            begin
                if (to_jsonb(new) - array['lue_le', 'courriel_le']) is distinct from (to_jsonb(old) - array['lue_le', 'courriel_le']) then
                    raise exception 'Une notification ne se modifie pas : on peut seulement la marquer lue.';
                end if;
                return new;
            end
            $$;
            create trigger contenu_immuable before update on notifications.notifications
                for each row execute function notifications.contenu_immuable();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications.notifications');
        DB::statement('drop function if exists notifications.contenu_immuable()');
    }
};
