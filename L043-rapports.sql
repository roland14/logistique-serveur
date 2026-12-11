-- =====================================================================
-- L043 : rapports de consommation (listes d'articles)
-- Seulement si « php artisan migrate » n'aboutit pas : Supabase -> SQL Editor -> Run. Peut être relancé.
-- =====================================================================
begin;
set local lock_timeout = '10s';
create table if not exists catalogue.rapports (
  id uuid not null default gen_random_uuid() primary key,
  code varchar(30) not null unique,
  nom varchar(120) not null,
  ordre integer not null default 100,
  actif boolean not null default true,
  cree_le timestamptz not null default current_timestamp,
  modifie_le timestamptz not null default current_timestamp
);
create table if not exists catalogue.rapports_articles (
  rapport_id uuid not null references catalogue.rapports (id) on delete cascade,
  article_id uuid not null references catalogue.articles (id) on delete cascade,
  ordre integer not null default 0,
  cree_le timestamptz not null default current_timestamp,
  primary key (rapport_id, article_id)
);
create index if not exists catalogue_rapports_articles_article_id_index on catalogue.rapports_articles (article_id);
insert into catalogue.rapports (code, nom, ordre) values
  ('KIT_INSTALLATION', 'Kit d''installation', 10), ('EXTENSION', 'Matériel d''extension', 20), ('EXPLOITATION', 'Matériels d''exploitation', 30)
  on conflict (code) do nothing;
insert into public.migrations (migration, batch)
select '2026_12_11_400000_rapports', x.lot from (select coalesce(max(batch), 0) + 1 as lot from public.migrations) x
where not exists (select 1 from public.migrations where migration = '2026_12_11_400000_rapports');
commit;
select 'Rapports installés' as resultat, (select count(*) from catalogue.rapports) as rapports;
