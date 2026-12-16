<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Personnalisation des documents imprimés (Paramétrage → Documents) : une ligne « general » (société, pieds de page,
 * couleur, code QR, logo) et une ligne par modèle de document (titre, signatures, texte en bas). Le logo est gardé dans
 * la base : il survit aux redéploiements, même sur un hébergement sans disque durable.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create table if not exists socle.documents_reglages (
                cle varchar(40) primary key,
                valeurs jsonb not null default '{}'::jsonb,
                logo bytea,
                logo_type varchar(20),
                modifie_le timestamptz not null default now(),
                modifie_par uuid
            );
            comment on table socle.documents_reglages is 'Personnalisation des documents PDF : en-tête, pieds de page, logo, code QR, signatures';
        SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists socle.documents_reglages');
    }
};
