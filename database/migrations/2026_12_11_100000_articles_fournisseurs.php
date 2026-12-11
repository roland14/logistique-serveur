<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Un article peut venir de plusieurs fournisseurs ; l'un d'eux est le principal.
 * Chaque lien garde la référence chez ce fournisseur, le dernier prix payé, la dernière livraison et le délai.
 * Les liens se créent et se mettent à jour à partir des documents (bon de commande validé, réception du BL).
 * catalogue.articles.fournisseur_id reste rempli avec le fournisseur principal (lecture simple).
 *
 * Les bons d'entrée gardent aussi le fournisseur choisi dans la liste (en plus de son nom en texte).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Sécurité : si la colonne du lot L036 manque encore, on l'ajoute ici.
        if (! Schema::hasColumn('catalogue.articles', 'fournisseur_id')) {
            Schema::table('catalogue.articles', fn (Blueprint $t) => $t->uuid('fournisseur_id')->nullable()->index());
            Schema::table('catalogue.articles', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs'));
        }
        if (Schema::hasTable('achats.articles_fournisseurs')) {
            return;
        }

        Schema::create('achats.articles_fournisseurs', function (Blueprint $t) {
            $t->cleUuid();
            $t->uuid('article_id');
            $t->uuid('fournisseur_id');
            $t->string('reference_fournisseur', 60)->nullable();   // code de l'article chez ce fournisseur (sur son BL, ses factures)
            $t->decimal('dernier_prix', 16, 2)->nullable();
            $t->string('devise', 3)->default('XAF');
            $t->date('derniere_livraison')->nullable();
            $t->integer('delai_jours')->nullable();
            $t->boolean('principal')->default(false);
            $t->colonnesSuivi();
            $t->unique(['article_id', 'fournisseur_id']);
            $t->index('fournisseur_id');
        });
        Schema::table('achats.articles_fournisseurs', function (Blueprint $t) {
            $t->foreign('article_id')->references('id')->on('catalogue.articles')->cascadeOnDelete();
            $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs');
        });
        // Un seul fournisseur principal par article
        DB::statement('create unique index articles_fournisseurs_un_principal on achats.articles_fournisseurs (article_id) where principal');

        // Reprise : le fournisseur habituel déjà saisi devient le principal
        DB::statement('insert into achats.articles_fournisseurs (article_id, fournisseur_id, principal)
            select id, fournisseur_id, true from catalogue.articles where fournisseur_id is not null');

        // Reprise de l'historique : dernier prix et dernière livraison de chaque article chez chaque fournisseur
        DB::statement("
            insert into achats.articles_fournisseurs (article_id, fournisseur_id, dernier_prix, devise, derniere_livraison)
            select distinct on (l.article_id, c.fournisseur_id) l.article_id, c.fournisseur_id, l.prix_unitaire, c.devise, p.date_piece
            from achats.receptions r
            join achats.lignes l on l.id = r.ligne_id
            join achats.commandes c on c.id = l.commande_id
            join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE'
            order by l.article_id, c.fournisseur_id, p.date_piece desc
            on conflict (article_id, fournisseur_id) do update
                set dernier_prix = excluded.dernier_prix, devise = excluded.devise, derniere_livraison = excluded.derniere_livraison");
        // Les articles sans fournisseur principal prennent celui de leur dernière livraison
        DB::statement("
            update achats.articles_fournisseurs af set principal = true
            from (select distinct on (article_id) id from achats.articles_fournisseurs x
                  where not exists (select 1 from achats.articles_fournisseurs y where y.article_id = x.article_id and y.principal)
                  order by article_id, derniere_livraison desc nulls last) choix
            where af.id = choix.id");
        DB::statement('update catalogue.articles a set fournisseur_id = af.fournisseur_id
            from achats.articles_fournisseurs af where af.article_id = a.id and af.principal and a.fournisseur_id is null');

        if (! Schema::hasColumn('stock.pieces', 'fournisseur_id')) {
            Schema::table('stock.pieces', function (Blueprint $t) {
                $t->uuid('fournisseur_id')->nullable()->index();
            });
            Schema::table('stock.pieces', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('id')->on('achats.fournisseurs'));
        }
    }

    public function down(): void
    {
        Schema::table('stock.pieces', function (Blueprint $t) {
            $t->dropForeign(['fournisseur_id']);
            $t->dropColumn('fournisseur_id');
        });
        Schema::dropIfExists('achats.articles_fournisseurs');
    }
};
