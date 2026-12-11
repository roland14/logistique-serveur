<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Référentiels gérés à l'écran (demande de la logistique : « tout doit être dynamique ») :
 *  - localités (Brazzaville, Pointe-Noire, Oyo…) : une localité regroupe ses sites de stockage (magasin, entrepôt…) ;
 *  - types de site (magasin, entrepôt, dépôt…) : liste libre au lieu d'une liste figée dans le code ;
 *  - préfixe des familles et sous-familles : sert à fabriquer la référence des nouveaux articles
 *    (1re lettre famille + 1re lettre sous-famille + numéro : IMMO / IPLOOK -> II001) ;
 *  - emplois (raccordement, maintenance, vente / transfert de ligne…) : l'usage du matériel, noté sur les bons,
 *    comme la colonne EMPLOI du fichier Excel du magasin.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---------------------------------------------------------------- localités
        Schema::create('socle.localites', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 20)->unique();
            $t->string('nom', 80);
            $t->string('region', 80)->nullable();          // département
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });
        Schema::table('socle.sites', function (Blueprint $t) {
            $t->uuid('localite_id')->nullable();
            $t->foreign('localite_id')->references('id')->on('socle.localites');
        });
        // Reprise : une localité par valeur déjà saisie dans les sites
        $noms = DB::table('socle.sites')->whereNotNull('localite')->whereRaw("trim(localite) <> ''")
            ->selectRaw('distinct trim(localite) as nom')->pluck('nom');
        foreach ($noms as $nom) {
            $code = self::code($nom, 20);
            $id = DB::table('socle.localites')->where('code', $code)->value('id')
                ?? DB::table('socle.localites')->insertGetId(['code' => $code, 'nom' => $nom], 'id');
            DB::table('socle.sites')->whereRaw('trim(localite) = ?', [$nom])->update(['localite_id' => $id]);
        }

        // ---------------------------------------------------------------- types de site
        Schema::create('socle.types_site', function (Blueprint $t) {
            $t->string('code', 20)->primary();
            $t->string('libelle', 80);
            $t->integer('ordre')->default(100);
            $t->boolean('actif')->default(true);
        });
        DB::table('socle.types_site')->insert([
            ['code' => 'MAGASIN', 'libelle' => 'Magasin', 'ordre' => 10],
            ['code' => 'ENTREPOT', 'libelle' => 'Entrepôt', 'ordre' => 20],
            ['code' => 'DEPOT', 'libelle' => 'Dépôt', 'ordre' => 30],
        ]);
        foreach (DB::table('socle.sites')->distinct()->pluck('type_site') as $type) {
            DB::table('socle.types_site')->insertOrIgnore(['code' => $type, 'libelle' => ucfirst(mb_strtolower($type))]);
        }
        DB::statement('alter table socle.sites add constraint sites_type_site_fk foreign key (type_site)
                       references socle.types_site (code) on update cascade');

        // ---------------------------------------------------------------- préfixe des familles
        Schema::table('catalogue.familles', function (Blueprint $t) {
            $t->string('prefixe', 3)->nullable();
        });
        DB::statement("update catalogue.familles set prefixe = upper(left(translate(nom, 'ÉÈÊËÀÂÄÎÏÔÖÙÛÜÇéèêëàâäîïôöùûüç', 'EEEEAAAIIOOUUUCeeeeaaaiioouuuc'), 1))");

        // ---------------------------------------------------------------- emplois
        Schema::create('stock.emplois', function (Blueprint $t) {
            $t->cleUuid();
            $t->string('code', 10)->unique();
            $t->string('libelle', 120);
            $t->integer('ordre')->default(100);
            $t->boolean('actif')->default(true);
            $t->colonnesSuivi();
        });
        // Liste reprise du fichier Excel du magasin (feuille « Base de donnée articles », colonne EMPLOI).
        $emplois = ['Déploiement / Extension', 'Raccordement', 'Vente / Transfert de ligne', 'Maintenance / Entretien / Dépannage',
            'Changement défectueux', 'Pièces et consommables automobiles', 'Pièces et consommables énergie', 'Autres articles moyens généraux',
            'Fourniture de bureau', 'Goodies', 'Outils de travail', 'Entrée', 'Nivellement de stock ou transfert', 'Retour en stock',
            'Immobilisations entreposées au magasin', 'Conso informatique'];
        foreach ($emplois as $i => $libelle) {
            DB::table('stock.emplois')->insert(['code' => str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT), 'libelle' => $libelle, 'ordre' => ($i + 1) * 10]);
        }
        Schema::table('stock.pieces', function (Blueprint $t) {
            $t->uuid('emploi_id')->nullable();
            $t->foreign('emploi_id')->references('id')->on('stock.emplois');
            $t->index('emploi_id');
        });
    }

    public function down(): void
    {
        Schema::table('stock.pieces', fn (Blueprint $t) => $t->dropColumn('emploi_id'));
        Schema::dropIfExists('stock.emplois');
        Schema::table('catalogue.familles', fn (Blueprint $t) => $t->dropColumn('prefixe'));
        DB::statement('alter table socle.sites drop constraint if exists sites_type_site_fk');
        Schema::dropIfExists('socle.types_site');
        Schema::table('socle.sites', fn (Blueprint $t) => $t->dropColumn('localite_id'));
        Schema::dropIfExists('socle.localites');
    }

    /** « Pointe Noire » -> « POINTE-NOIRE » */
    private static function code(string $nom, int $max): string
    {
        $t = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT', $nom) ?: $nom), '-'));

        return substr($t ?: 'LOC', 0, $max);
    }
};
