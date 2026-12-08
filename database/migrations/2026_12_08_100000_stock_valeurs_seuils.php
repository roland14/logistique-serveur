<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock : valeur du stock et seuils de réapprovisionnement.
 *  - valorisation au coût unitaire moyen pondéré (CUMP), par site et par article : chaque entrée recalcule le CUMP,
 *    chaque sortie part au CUMP du moment ; chaque mouvement garde son coût et sa valeur ;
 *  - seuils par site et par article : minimum (alerte, point de commande) et maximum (niveau à recompléter).
 * Les réservations ne sont pas stockées : ce sont les restes à servir des demandes approuvées (module Demandes).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Ajout de colonnes : n'active pas le déclencheur qui interdit de modifier un mouvement.
        Schema::table('stock.mouvements', function (Blueprint $t) {
            $t->decimal('cout_unitaire', 18, 4)->nullable();
            $t->decimal('valeur', 20, 4)->nullable();
        });

        // Quantité et valeur totales par site et article (tous emplacements et lots confondus) : CUMP = valeur / quantité.
        Schema::create('stock.couts', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('article_id')->constrained('catalogue.articles');
            $t->decimal('quantite', 14, 3)->default(0);
            $t->decimal('valeur', 20, 4)->default(0);
            $t->timestampTz('modifie_le')->useCurrent();
            $t->primary(['site_id', 'article_id']);
        });
        DB::statement('alter table stock.couts add constraint couts_positifs check (quantite >= 0 and valeur >= 0)');
        // Stock déjà présent : repris à valeur zéro (les entrées suivantes avec un prix fixeront le CUMP).
        DB::statement('insert into stock.couts (site_id, article_id, quantite, valeur)
            select site_id, article_id, sum(quantite), 0 from stock.stocks group by site_id, article_id having sum(quantite) > 0');

        Schema::create('stock.seuils', function (Blueprint $t) {
            $t->foreignUuid('site_id')->constrained('socle.sites');
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles');
            $t->decimal('minimum', 14, 3);
            $t->decimal('maximum', 14, 3);
            $t->colonnesSuivi();
            $t->primary(['site_id', 'article_id']);
        });
        DB::statement('alter table stock.seuils add constraint seuils_coherents check (minimum >= 0 and maximum > 0 and maximum >= minimum)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock.seuils');
        Schema::dropIfExists('stock.couts');
        Schema::table('stock.mouvements', fn (Blueprint $t) => $t->dropColumn(['cout_unitaire', 'valeur']));
    }
};
