<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rapports de consommation : listes d'articles (Kit d'installation, Matériel d'extension, Matériels d'exploitation…).
 * Un article peut figurer dans plusieurs rapports (une jarretière dans le kit ET dans l'extension).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('catalogue.rapports')) {
            Schema::create('catalogue.rapports', function (Blueprint $t) {
                $t->cleUuid();
                $t->string('code', 30)->unique();
                $t->string('nom', 120);
                $t->integer('ordre')->default(100);
                $t->boolean('actif')->default(true);
                $t->colonnesSuivi();
            });
        }
        if (! Schema::hasTable('catalogue.rapports_articles')) {
            Schema::create('catalogue.rapports_articles', function (Blueprint $t) {
                $t->uuid('rapport_id');
                $t->uuid('article_id')->index();
                $t->integer('ordre')->default(0);
                $t->timestampTz('cree_le')->useCurrent();
                $t->primary(['rapport_id', 'article_id']);
            });
            Schema::table('catalogue.rapports_articles', function (Blueprint $t) {
                $t->foreign('rapport_id')->references('id')->on('catalogue.rapports')->cascadeOnDelete();
                $t->foreign('article_id')->references('id')->on('catalogue.articles')->cascadeOnDelete();
            });
        }
        DB::statement("insert into catalogue.rapports (code, nom, ordre) values
            ('KIT_INSTALLATION', 'Kit d''installation', 10), ('EXTENSION', 'Matériel d''extension', 20), ('EXPLOITATION', 'Matériels d''exploitation', 30)
            on conflict (code) do nothing");
    }

    public function down(): void
    {
        Schema::dropIfExists('catalogue.rapports_articles');
        Schema::dropIfExists('catalogue.rapports');
    }
};
