-- =====================================================================
-- L046 : historique repris du fichier Excel (journal des entrées et sorties)
-- Seulement si « php artisan migrate » n'aboutit pas : Supabase -> SQL Editor -> Run. Peut être relancé.
-- =====================================================================
begin;
set local lock_timeout = '10s';
create table if not exists stock.historique_excel (
    id bigserial primary key,
    article_id uuid not null references catalogue.articles(id),
    site_id uuid not null references socle.sites(id),
    date_mouvement date not null,
    sens smallint not null check (sens in (1, -1)),
    quantite numeric(18,3) not null check (quantite > 0),
    consommation boolean not null default false,
    emploi varchar(10),
    emploi_libelle varchar(80),
    document varchar(60),
    fournisseur varchar(150),
    demandeur varchar(150),
    beneficiaire varchar(150),
    projet varchar(200),
    commentaire varchar(500),
    magasin varchar(60),
    ligne_source integer,
    importe_le timestamptz not null default now(),
    importe_par uuid
);
create index if not exists historique_excel_article_site_date on stock.historique_excel (article_id, site_id, date_mouvement);
create index if not exists historique_excel_conso on stock.historique_excel (date_mouvement) where consommation;
create index if not exists historique_excel_site on stock.historique_excel (site_id);
comment on table stock.historique_excel is 'Journal Excel repris (avant l''application) : consultation et consommation, jamais le stock';
insert into public.migrations (migration, batch)
select '2026_12_14_100000_historique_excel', x.lot from (select coalesce(max(batch), 0) + 1 as lot from public.migrations) x
where not exists (select 1 from public.migrations where migration = '2026_12_14_100000_historique_excel');
commit;
select 'Historique Excel installé' as resultat, to_regclass('stock.historique_excel') as tableau;
