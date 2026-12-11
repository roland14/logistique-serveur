-- =====================================================================
-- L038 : bons de commande du service achats enregistrés dans l'application
-- Seulement si « php artisan migrate » n'aboutit pas : Supabase -> SQL Editor -> Run.
-- Peut être relancé sans risque.
-- =====================================================================
begin;
set local lock_timeout = '10s';
alter table achats.commandes add column if not exists externe boolean not null default false;
alter table achats.commandes add column if not exists numero_achats varchar(60) null;
create index if not exists achats_commandes_fournisseur_id_numero_achats_index on achats.commandes (fournisseur_id, numero_achats);
insert into public.migrations (migration, batch)
select '2026_12_11_300000_commandes_service_achats', x.lot
from (select coalesce(max(batch), 0) + 1 as lot from public.migrations) x
where not exists (select 1 from public.migrations where migration = '2026_12_11_300000_commandes_service_achats');
commit;
select 'Bons du service achats : installé' as resultat;
