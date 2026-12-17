<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Retour d'un prêt rapporté par quelqu'un d'autre que l'emprunteur (un collègue envoyé à sa place) : on garde qui a
 * rapporté le matériel (un demandeur connu, ou un nom saisi). Le prêt reste au nom de l'emprunteur.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table prets.retours add column rendu_par_demandeur_id uuid null references socle.demandeurs(id)');
        DB::statement('alter table prets.retours add column rendu_par varchar(200) null');
        // Retours déjà enregistrés : rapportés par l'emprunteur
        DB::statement('update prets.retours r set rendu_par = p.agent, rendu_par_demandeur_id = p.demandeur_id
                         from prets.prets p where p.id = r.pret_id and r.rendu_par is null');
    }

    public function down(): void
    {
        DB::statement('alter table prets.retours drop column if exists rendu_par_demandeur_id');
        DB::statement('alter table prets.retours drop column if exists rendu_par');
    }
};
