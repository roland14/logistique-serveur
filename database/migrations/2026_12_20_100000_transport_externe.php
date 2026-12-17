<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Transport par un prestataire : le matériel ne part pas toujours avec nos véhicules. Il peut être confié à une agence
 * de fret routier (compagnie de cars, ex. Océan du Nord) ou à une compagnie aérienne. On garde le mode de transport,
 * le transporteur, le n° de bordereau ou de LTA, le lieu de retrait à l'arrivée, l'arrivée prévue et les frais.
 *
 * Les transferts et les expéditions existants ne sont pas modifiés (ils sont protégés par des triggers) : les colonnes
 * sont ajoutées avec leur valeur par défaut, et une ancienne expédition partie avec une mission se lit « nos véhicules ».
 */
return new class extends Migration
{
    private const COLONNES = "
        add column if not exists numero_suivi varchar(60) null,
        add column if not exists frais_transport numeric(14, 2) null,
        add column if not exists telephone_transporteur varchar(40) null,
        add column if not exists lieu_retrait varchar(200) null,
        add column if not exists arrivee_prevue date null";

    /** Colonnes qu'un transfert peut encore changer : réception, annulation, et transport tant qu'il est en route. */
    private const MODIFIABLES = "'statut', 'date_reception', 'piece_reception_id', 'recu_par', 'commentaire_reception',
        'motif_annulation', 'modifie_le'";

    private const TRANSPORT = "'mode_transport', 'transporteur', 'vehicule', 'chauffeur', 'numero_suivi', 'frais_transport',
        'telephone_transporteur', 'lieu_retrait', 'arrivee_prevue'";

    public function up(): void
    {
        // Valeur par défaut posée à l'ajout de la colonne : aucune ligne n'est mise à jour (le trigger n'est pas déclenché)
        DB::statement("alter table stock.transferts add column if not exists mode_transport varchar(10) not null default 'INTERNE',".self::COLONNES);
        DB::statement('alter table stock.transferts drop constraint if exists transferts_mode_transport, drop constraint if exists transferts_frais_positifs');
        DB::statement("alter table stock.transferts add constraint transferts_mode_transport
            check (mode_transport in ('INTERNE', 'ROUTIER', 'AERIEN', 'AUTRE'))");
        DB::statement('alter table stock.transferts add constraint transferts_frais_positifs check (frais_transport is null or frais_transport >= 0)');
        self::triggerTransferts(true);

        // Expédition : le mode est fixé au départ (vide tant qu'elle est préparée)
        DB::statement('alter table transport.expeditions add column if not exists mode_transport varchar(10) null,'.self::COLONNES.",
            add column if not exists transporteur varchar(150) null,
            add column if not exists vehicule_externe varchar(60) null");
        DB::statement('alter table transport.expeditions drop constraint if exists expeditions_mode_transport, drop constraint if exists expeditions_frais_positifs');
        DB::statement("alter table transport.expeditions add constraint expeditions_mode_transport
            check (mode_transport is null or mode_transport in ('INTERNE', 'ROUTIER', 'AERIEN', 'AUTRE'))");
        DB::statement('alter table transport.expeditions add constraint expeditions_frais_positifs check (frais_transport is null or frais_transport >= 0)');
        DB::statement('create index if not exists transferts_transporteur on stock.transferts (lower(transporteur)) where transporteur is not null');
    }

    public function down(): void
    {
        self::triggerTransferts(false);
        DB::statement('drop index if exists stock.transferts_transporteur');
        DB::statement('alter table transport.expeditions drop constraint if exists expeditions_mode_transport,
            drop constraint if exists expeditions_frais_positifs, drop column if exists mode_transport, drop column if exists numero_suivi,
            drop column if exists frais_transport, drop column if exists telephone_transporteur, drop column if exists lieu_retrait,
            drop column if exists arrivee_prevue, drop column if exists transporteur, drop column if exists vehicule_externe');
        DB::statement('alter table stock.transferts drop constraint if exists transferts_mode_transport,
            drop constraint if exists transferts_frais_positifs, drop column if exists mode_transport, drop column if exists numero_suivi,
            drop column if exists frais_transport, drop column if exists telephone_transporteur, drop column if exists lieu_retrait,
            drop column if exists arrivee_prevue');
    }

    /** $transport = true : les informations de transport se complètent tant que le transfert est en route (départ d'un nivellement). */
    private static function triggerTransferts(bool $transport): void
    {
        $libres = self::MODIFIABLES.($transport ? ', '.self::TRANSPORT : '');
        DB::unprepared(<<<SQL
            create or replace function stock.transferts_immuables() returns trigger language plpgsql as \$\$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un transfert ne s''efface pas : annulez-le.';
                end if;
                if (to_jsonb(new) - array[{$libres}]) is distinct from (to_jsonb(old) - array[{$libres}])
                   or old.statut <> 'EN_TRANSIT' then
                    raise exception 'Le transfert % ne se modifie pas (seules sa réception ou son annulation, une seule fois).', old.numero;
                end if;
                return new;
            end
            \$\$;
        SQL);
    }
};
