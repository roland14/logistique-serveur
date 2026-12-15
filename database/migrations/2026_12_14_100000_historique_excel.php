<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Historique repris du fichier Excel (journal des entrées et sorties d'avant l'application).
 * Lecture seule : il ne touche jamais au stock (le stock de départ vient de l'import « Stock initial »).
 * Il sert à la consommation des rapports et des analyses, et s'affiche sur la fiche article.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock.historique_excel')) {
            return;
        }
        DB::unprepared(<<<'SQL'
            create table stock.historique_excel (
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
            create index historique_excel_article_site_date on stock.historique_excel (article_id, site_id, date_mouvement);
            create index historique_excel_conso on stock.historique_excel (date_mouvement) where consommation;
            create index historique_excel_site on stock.historique_excel (site_id);
            comment on table stock.historique_excel is 'Journal Excel repris (avant l''application) : consultation et consommation, jamais le stock';
        SQL);
    }

    public function down(): void
    {
        DB::statement('drop table if exists stock.historique_excel');
    }
};
