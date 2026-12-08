<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Module Catalogue : unités (avec les unités courantes), familles, articles et leurs codes
 * (références, anciens codes du fichier Excel, codes fournisseurs, codes-barres).
 * Le catalogue est national : un article existe une seule fois, quel que soit le site qui le stocke.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalogue.unites', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 12)->unique();
            $t->string('nom', 60);
            $t->smallInteger('decimales')->default(0);              // 0 = quantités entières seulement
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });

        Schema::create('catalogue.familles', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 20)->unique();
            $t->string('nom', 120);
            $t->uuid('parent_id')->nullable()->index();                // renseigné : c'est une sous-famille
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });
        // Clé vers la même table : ajoutée après la création, une fois la clé primaire en place
        // (dans un même Schema::create, Laravel pose la clé étrangère avant la clé primaire).
        Schema::table('catalogue.familles', function (Blueprint $t) {
            $t->foreign('parent_id')->references('id')->on('catalogue.familles');
        });

        Schema::create('catalogue.articles', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('reference', 40)->unique();
            $t->string('designation', 250);
            $t->text('description')->nullable();
            $t->foreignUuid('famille_id')->nullable()->index()->constrained('catalogue.familles');
            $t->foreignUuid('unite_id')->constrained('catalogue.unites');
            $t->string('type_article', 20)->default('CONSOMMABLE');  // CONSOMMABLE | EQUIPEMENT | OUTILLAGE | PIECE_VEHICULE
            $t->string('mode_suivi', 10)->default('AUCUN');          // AUCUN | SERIE | LOT
            $t->boolean('perissable')->default(false);
            $t->string('code_barres', 60)->nullable()->unique();
            $t->string('marque', 80)->nullable();
            $t->string('modele', 80)->nullable();
            $t->string('reference_fabricant', 80)->nullable();
            $t->boolean('actif')->default(true);
            // Référence, désignation, marque, codes… en minuscules et sans accents, pour la recherche rapide
            $t->text('texte_recherche')->default('');
            $t->colonnesSuivi();
        });
        DB::statement("alter table catalogue.articles add constraint articles_type_valide
            check (type_article in ('CONSOMMABLE', 'EQUIPEMENT', 'OUTILLAGE', 'PIECE_VEHICULE'))");
        DB::statement("alter table catalogue.articles add constraint articles_suivi_valide check (mode_suivi in ('AUCUN', 'SERIE', 'LOT'))");
        DB::statement("alter table catalogue.articles add constraint articles_perissable_par_lot check (not perissable or mode_suivi = 'LOT')");

        // Autre code qui désigne le même article : ancienne référence, code fournisseur, code-barres
        Schema::create('catalogue.codes_articles', function (Blueprint $t) {
            $t->cleUuid();
            $t->foreignUuid('article_id')->index()->constrained('catalogue.articles')->cascadeOnDelete();
            $t->string('code', 60)->unique();
            $t->string('origine', 20)->default('ANCIEN');            // ANCIEN | FOURNISSEUR | CODE_BARRES | AUTRE
            $t->string('commentaire', 200)->nullable();
            $t->colonnesSuivi();
        });

        // Unités courantes (modifiables ensuite dans l'application)
        $unites = [['U', 'Unité', 0], ['PAIRE', 'Paire', 0], ['JEU', 'Jeu', 0], ['LOT', 'Lot', 0], ['BOITE', 'Boîte', 0],
                   ['CARTON', 'Carton', 0], ['PAQUET', 'Paquet', 0], ['ROULEAU', 'Rouleau', 0], ['BOBINE', 'Bobine', 0],
                   ['M', 'Mètre', 2], ['KM', 'Kilomètre', 3], ['KG', 'Kilogramme', 3], ['L', 'Litre', 2]];
        foreach ($unites as [$code, $nom, $decimales]) {
            DB::table('catalogue.unites')->insert(['code' => $code, 'nom' => $nom, 'decimales' => $decimales]);
        }
    }

    public function down(): void
    {
        foreach (['codes_articles', 'articles', 'familles', 'unites'] as $table) {
            Schema::dropIfExists("catalogue.{$table}");
        }
    }
};
