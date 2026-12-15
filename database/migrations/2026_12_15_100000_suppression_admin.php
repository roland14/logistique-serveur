<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Les bons et leurs mouvements restent immuables, SAUF pendant une suppression faite par un administrateur
 * (Administration\Services\Suppressions) : celle-ci active, pour sa seule transaction, le réglage
 * « logistique.suppression_admin » (set_config(..., true) : effacé à la fin de la transaction).
 * Toute autre modification ou suppression reste refusée par la base, comme avant.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function stock.pieces_immuables() returns trigger language plpgsql as $$
            begin
                if current_setting('logistique.suppression_admin', true) = 'oui' then
                    return case when tg_op = 'DELETE' then old else new end;
                end if;
                if tg_op = 'DELETE' then
                    raise exception 'Un bon ne s''efface pas : annulez-le.';
                end if;
                if (to_jsonb(new) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   is distinct from (to_jsonb(old) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   or old.statut <> 'VALIDE' then
                    raise exception 'Le bon % ne se modifie pas (seule son annulation est possible, une seule fois).', old.numero;
                end if;
                return new;
            end
            $$;
            create or replace function stock.mouvements_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' and current_setting('logistique.suppression_admin', true) = 'oui' then
                    return old;
                end if;
                raise exception 'Un mouvement de stock ne se modifie pas et ne s''efface pas : annulez le bon.';
            end
            $$;
            create or replace function stock.mouvement_series_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' and current_setting('logistique.suppression_admin', true) = 'oui' then
                    return old;
                end if;
                raise exception 'Le lien entre un mouvement et ses numéros de série ne se modifie pas et ne s''efface pas.';
            end
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function stock.pieces_immuables() returns trigger language plpgsql as $$
            begin
                if tg_op = 'DELETE' then
                    raise exception 'Un bon ne s''efface pas : annulez-le.';
                end if;
                if (to_jsonb(new) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   is distinct from (to_jsonb(old) - array['statut', 'annulee_par_piece_id', 'motif_annulation', 'modifie_le'])
                   or old.statut <> 'VALIDE' then
                    raise exception 'Le bon % ne se modifie pas (seule son annulation est possible, une seule fois).', old.numero;
                end if;
                return new;
            end
            $$;
            create or replace function stock.mouvements_immuables() returns trigger language plpgsql as $$
            begin
                raise exception 'Un mouvement de stock ne se modifie pas et ne s''efface pas : annulez le bon.';
            end
            $$;
            create or replace function stock.mouvement_series_immuables() returns trigger language plpgsql as $$
            begin
                raise exception 'Le lien entre un mouvement et ses numéros de série ne se modifie pas et ne s''efface pas.';
            end
            $$;
        SQL);
    }
};
