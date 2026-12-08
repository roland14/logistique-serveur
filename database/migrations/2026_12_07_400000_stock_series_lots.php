<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock : numéros de série et lots.
 *  - un article suivi par SÉRIE : chaque appareil a son numéro ; on sait à tout moment où il est et par où il est passé ;
 *  - un article suivi par LOT : le stock est tenu par lot (avec date de péremption) ; les sorties prennent d'abord
 *    le lot qui périme le plus tôt (FEFO).
 * Les soldes deviennent « par lot » : la clé de la table stocks inclut lot_id (valeur « sans lot » pour les autres articles).
 */
return new class extends Migration
{
    private const SANS_LOT = '00000000-0000-0000-0000-000000000000';

    public function up(): void
    {
        Schema::create('stock.lots', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->string('numero', 60);
            $t->date('date_peremption')->nullable();
            $t->colonnesSuivi();
            $t->unique(['article_id', 'numero']);
        });

        Schema::create('stock.series', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->string('numero', 80)->index();
            $t->string('statut', 12);                         // EN_STOCK | EN_TRANSIT | SORTI | REBUT | PERDU | HORS_STOCK
            $t->foreignUuid('site_id')->nullable()->constrained('socle.sites');
            $t->foreignUuid('emplacement_id')->nullable()->constrained('stock.emplacements');
            $t->foreignUuid('transfert_id')->nullable()->constrained('stock.transferts');
            $t->colonnesSuivi();
            $t->unique(['article_id', 'numero']);
            $t->index(['site_id', 'emplacement_id', 'article_id']);
        });
        DB::statement("alter table stock.series add constraint series_statut_valide
            check (statut in ('EN_STOCK', 'EN_TRANSIT', 'SORTI', 'REBUT', 'PERDU', 'HORS_STOCK'))");
        DB::statement("alter table stock.series add constraint series_en_stock_localisee
            check (statut <> 'EN_STOCK' or (site_id is not null and emplacement_id is not null))");

        // Quels appareils chaque mouvement a déplacés : l'historique complet d'un numéro de série.
        Schema::create('stock.mouvement_series', function (Blueprint $t) {
            $t->foreignUuid('mouvement_id')->constrained('stock.mouvements');
            $t->foreignUuid('serie_id')->index()->constrained('stock.series');
            $t->primary(['mouvement_id', 'serie_id']);
        });

        Schema::table('stock.mouvements', function (Blueprint $t) {
            $t->foreignUuid('lot_id')->nullable()->constrained('stock.lots');
        });
        Schema::table('stock.transfert_lignes', function (Blueprint $t) {
            $t->foreignUuid('lot_id')->nullable()->constrained('stock.lots');
        });

        // Soldes par lot : nouvelle colonne, puis nouvelle clé primaire (site, emplacement, article, lot).
        DB::statement("alter table stock.stocks add column lot_id uuid not null default '".self::SANS_LOT."'");
        self::remplacerClePrimaire(['site_id', 'emplacement_id', 'article_id', 'lot_id']);

        DB::unprepared(<<<'SQL'
            create or replace function stock.mouvement_series_immuables() returns trigger language plpgsql as $$
            begin
                raise exception 'Le lien entre un mouvement et ses numéros de série ne se modifie pas et ne s''efface pas.';
            end
            $$;
            create trigger mouvement_series_immuables before update or delete on stock.mouvement_series
                for each row execute function stock.mouvement_series_immuables();
            create trigger vidage_interdit before truncate on stock.mouvement_series
                for each statement execute function stock.vidage_interdit();
            SQL);
    }

    public function down(): void
    {
        DB::statement('delete from stock.stocks where lot_id <> ?', [self::SANS_LOT]);
        self::remplacerClePrimaire(['site_id', 'emplacement_id', 'article_id']);
        DB::statement('alter table stock.stocks drop column lot_id');
        Schema::table('stock.transfert_lignes', fn (Blueprint $t) => $t->dropConstrainedForeignId('lot_id'));
        Schema::table('stock.mouvements', fn (Blueprint $t) => $t->dropConstrainedForeignId('lot_id'));
        Schema::dropIfExists('stock.mouvement_series');
        DB::statement('drop function if exists stock.mouvement_series_immuables()');
        Schema::dropIfExists('stock.series');
        Schema::dropIfExists('stock.lots');
    }

    /** La clé primaire de stocks a été nommée par PostgreSQL : on la retrouve par son type plutôt que par son nom. */
    private static function remplacerClePrimaire(array $colonnes): void
    {
        DB::unprepared(<<<'SQL'
            do $$
            declare nom text;
            begin
                select conname into nom from pg_constraint where conrelid = 'stock.stocks'::regclass and contype = 'p';
                execute format('alter table stock.stocks drop constraint %I', nom);
            end
            $$;
            SQL);
        DB::statement('alter table stock.stocks add primary key ('.implode(', ', $colonnes).')');
    }
};
