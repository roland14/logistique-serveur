-- =====================================================================
-- L037 : plusieurs fournisseurs par article (un principal) + fournisseur sur les bons d'entrée
-- Seulement si « php artisan migrate » n'aboutit pas : Supabase -> SQL Editor -> Run.
-- Peut être relancé sans risque.
-- =====================================================================
begin;
set local lock_timeout = '10s';

-- Colonne du lot L036, si elle manque encore
alter table catalogue.articles add column if not exists fournisseur_id uuid null;
create index if not exists catalogue_articles_fournisseur_id_index on catalogue.articles (fournisseur_id);
do $$ begin
  if not exists (select 1 from pg_constraint where conname = 'catalogue_articles_fournisseur_id_foreign') then
    alter table catalogue.articles add constraint catalogue_articles_fournisseur_id_foreign foreign key (fournisseur_id) references achats.fournisseurs (id);
  end if;
end $$;

create table if not exists achats.articles_fournisseurs (
  id uuid not null default gen_random_uuid() primary key,
  article_id uuid not null,
  fournisseur_id uuid not null,
  reference_fournisseur varchar(60) null,
  dernier_prix numeric(16, 2) null,
  devise varchar(3) not null default 'XAF',
  derniere_livraison date null,
  delai_jours integer null,
  principal boolean not null default false,
  cree_le timestamptz not null default current_timestamp,
  modifie_le timestamptz not null default current_timestamp,
  constraint achats_articles_fournisseurs_article_id_fournisseur_id_unique unique (article_id, fournisseur_id),
  constraint achats_articles_fournisseurs_article_id_foreign foreign key (article_id) references catalogue.articles (id) on delete cascade,
  constraint achats_articles_fournisseurs_fournisseur_id_foreign foreign key (fournisseur_id) references achats.fournisseurs (id)
);
create index if not exists achats_articles_fournisseurs_fournisseur_id_index on achats.articles_fournisseurs (fournisseur_id);
create unique index if not exists articles_fournisseurs_un_principal on achats.articles_fournisseurs (article_id) where principal;

insert into achats.articles_fournisseurs (article_id, fournisseur_id, principal)
select id, fournisseur_id, true from catalogue.articles where fournisseur_id is not null
on conflict (article_id, fournisseur_id) do nothing;

insert into achats.articles_fournisseurs (article_id, fournisseur_id, dernier_prix, devise, derniere_livraison)
select distinct on (l.article_id, c.fournisseur_id) l.article_id, c.fournisseur_id, l.prix_unitaire, c.devise, p.date_piece
from achats.receptions r
join achats.lignes l on l.id = r.ligne_id
join achats.commandes c on c.id = l.commande_id
join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE'
order by l.article_id, c.fournisseur_id, p.date_piece desc
on conflict (article_id, fournisseur_id) do update
  set dernier_prix = excluded.dernier_prix, devise = excluded.devise, derniere_livraison = excluded.derniere_livraison;

update achats.articles_fournisseurs af set principal = true
from (select distinct on (article_id) id from achats.articles_fournisseurs x
      where not exists (select 1 from achats.articles_fournisseurs y where y.article_id = x.article_id and y.principal)
      order by article_id, derniere_livraison desc nulls last) choix
where af.id = choix.id;

update catalogue.articles a set fournisseur_id = af.fournisseur_id
from achats.articles_fournisseurs af where af.article_id = a.id and af.principal and a.fournisseur_id is null;

alter table stock.pieces add column if not exists fournisseur_id uuid null;
create index if not exists stock_pieces_fournisseur_id_index on stock.pieces (fournisseur_id);
do $$ begin
  if not exists (select 1 from pg_constraint where conname = 'stock_pieces_fournisseur_id_foreign') then
    alter table stock.pieces add constraint stock_pieces_fournisseur_id_foreign foreign key (fournisseur_id) references achats.fournisseurs (id);
  end if;
end $$;

insert into public.migrations (migration, batch)
select '2026_12_11_100000_articles_fournisseurs', x.lot
from (select coalesce(max(batch), 0) + 1 as lot from public.migrations) x
where not exists (select 1 from public.migrations where migration = '2026_12_11_100000_articles_fournisseurs');

commit;

select 'Liens article-fournisseur installés' as resultat,
  (select count(*) from achats.articles_fournisseurs) as liens,
  (select count(*) from catalogue.articles where fournisseur_id is null) as articles_sans_fournisseur;
