<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pièces jointes : scan du bon de livraison, facture, photo de casse, carte grise… rattachées à un bon, une commande,
 * une demande, un véhicule, une expédition, etc. Le fichier est rangé sur le disque du serveur ; la base garde
 * sa trace (nom, taille, empreinte SHA-256 qui prouve qu'il n'a pas été modifié). Une pièce jointe ne s'efface pas :
 * elle peut être retirée de la vue, avec un motif.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('socle.fichiers', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('entite', 30);                                   // piece, commande, demande, vehicule…
            $t->uuid('entite_id');
            $t->string('nom_original', 200);
            $t->string('type_mime', 120)->nullable();
            $t->bigInteger('taille');
            $t->string('empreinte', 64);                                // SHA-256 du contenu
            $t->string('chemin', 300);                                  // emplacement sur le disque du serveur
            $t->string('description', 250)->nullable();
            $t->foreignUuid('ajoute_par')->constrained('socle.utilisateurs');
            $t->timestampTz('cree_le')->useCurrent();
            $t->boolean('retire')->default(false);
            $t->string('motif_retrait', 250)->nullable();
            $t->foreignUuid('retire_par')->nullable()->constrained('socle.utilisateurs');
            $t->index(['entite', 'entite_id']);
        });

        DB::unprepared(<<<'SQL'
            create or replace function socle.fichiers_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Une pièce jointe ne s''efface pas : retirez-la avec un motif.';
                end if;
                if old.retire or (to_jsonb(new) - array['retire', 'motif_retrait', 'retire_par'])
                                 is distinct from (to_jsonb(old) - array['retire', 'motif_retrait', 'retire_par']) then
                    raise exception 'Une pièce jointe ne se modifie pas.';
                end if;
                return new;
            end
            $$;
            create trigger fichiers_immuables before update or delete on socle.fichiers
                for each row execute function socle.fichiers_immuables();
            create trigger vidage_interdit before truncate on socle.fichiers for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('socle.fichiers');
        DB::statement('drop function if exists socle.fichiers_immuables()');
    }
};
