<?php

namespace App\Modules\Referentiels\Services;

use App\Commun\Texte;
use Illuminate\Support\Facades\DB;

/**
 * Codes proposés automatiquement à partir d'un nom (familles, sites, localités, directions, unités…) et références
 * des nouveaux articles. On peut toujours les corriger à la main ; ici on garantit seulement qu'ils sont libres.
 */
final class Codes
{
    /** Où chercher si un code est déjà pris, et sa longueur maximale. */
    private const TABLES = [
        'famille' => ['catalogue.familles', 'code', 20],
        'site' => ['socle.sites', 'code', 20],
        'localite' => ['socle.localites', 'code', 20],
        'direction' => ['socle.directions', 'code', 20],
        'unite' => ['catalogue.unites', 'code', 12],
        'type_site' => ['socle.types_site', 'code', 20],
        'emploi' => ['stock.emplois', 'code', 10],
        'fournisseur' => ['achats.fournisseurs', 'code', 20],
        'departement' => ['socle.departements', 'code', 20],
        'lieu' => ['equipements.lieux', 'code', 30],
    ];

    public static function types(): array
    {
        return array_keys(self::TABLES);
    }

    /**
     * Code court proposé à partir d'un nom, sur le modèle des références d'articles : des lettres puis un numéro.
     *  - famille : sa lettre + numéro (INFORMATIQUE -> I01) ; sous-famille : lettre de la famille + la sienne (IMMO › IPLOOK -> II01) ;
     *  - site, localité, direction, type : initiales des mots (Magasin Brazzaville -> MB01, Pointe Noire -> PN01) ;
     *  - unité, emploi : les lettres seules si elles sont libres (Raccordement -> R), sinon avec un numéro.
     * Le numéro suit le plus grand déjà pris ; le code reste modifiable à l'écran.
     */
    public static function proposer(string $type, string $nom, ?string $parentId = null): string
    {
        [$table, $colonne, $max] = self::TABLES[$type];
        $lettres = $type === 'famille'
            ? ($parentId !== null ? self::lettresFamille($parentId) : '').self::initiale($nom)
            : self::initiales($nom);
        $lettres = substr($lettres, 0, $max - 2);
        if (in_array($type, ['unite', 'emploi'], true) && ! DB::table($table)->where($colonne, $lettres)->exists()) {
            return $lettres;
        }
        $n = DB::table($table)
            ->whereRaw("{$colonne} ~ ?", ['^'.preg_quote($lettres, '/').'[0-9]+$'])
            ->selectRaw("max(substring({$colonne} from ?)::int) as n", [strlen($lettres) + 1])
            ->value('n');

        return $lettres.str_pad((string) (((int) $n) + 1), 2, '0', STR_PAD_LEFT);
    }

    /** Lettre(s) d'une famille : son préfixe, sinon la 1re lettre de son nom. */
    private static function lettresFamille(string $id): string
    {
        $f = DB::table('catalogue.familles')->where('id', $id)->first(['nom', 'prefixe']);

        return $f ? ($f->prefixe ?: self::initiale($f->nom)) : '';
    }

    /** Initiales des mots qui comptent (3 au plus) : « Direction de la technique » -> « DT ». */
    public static function initiales(string $nom): string
    {
        $petits = ['de', 'du', 'des', 'd', 'la', 'le', 'les', 'l', 'et', 'en', 'a', 'au', 'aux', 'pour', 'sur'];
        $mots = array_filter(preg_split('/[^A-Za-z0-9]+/', self::sansAccents($nom)), fn ($m) => $m !== '' && ! in_array(strtolower($m), $petits, true));
        $lettres = implode('', array_map(fn ($m) => strtoupper($m[0]), array_slice(array_values($mots), 0, 3)));

        return $lettres !== '' ? $lettres : 'X';
    }

    public static function depuisNom(string $nom, int $max): string
    {
        $t = strtoupper(trim(preg_replace('/[^A-Za-z0-9]+/', '-', self::sansAccents($nom)), '-'));
        $t = substr($t ?: 'X', 0, $max);

        return rtrim($t, '-');
    }

    /** Première lettre d'un nom, sans accent, en majuscule (préfixe par défaut d'une famille). */
    public static function initiale(string $nom): string
    {
        return strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', self::sansAccents($nom)) ?: 'X', 0, 1));
    }

    private static function sansAccents(string $t): string
    {
        return strtr(Texte::nettoyer($t) ?? '', [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ÿ' => 'y',
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ç' => 'C', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Î' => 'I', 'Ï' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'œ' => 'oe', 'Œ' => 'OE',
        ]);
    }

    // ================================================================== références d'articles

    /**
     * Préfixe de référence pour une sous-famille : préfixe de la famille + préfixe de la sous-famille
     * (IMMO = I, IPLOOK = I -> « II »). Famille seule : celui de sa sous-famille GÉNÉRAL (« IG »). Sans famille : « X ».
     */
    public static function prefixeReference(?string $familleId): string
    {
        if ($familleId === null) {
            return 'X';
        }
        $f = DB::table('catalogue.familles')->where('id', $familleId)->first(['id', 'nom', 'prefixe', 'parent_id']);
        if ($f === null) {
            return 'X';
        }
        $propre = $f->prefixe ?: self::initiale($f->nom);
        if ($f->parent_id === null) {
            // Famille seule : l'article ira dans sa sous-famille GÉNÉRAL (lettre G, ou celle qu'on lui a donnée)
            $general = DB::table('catalogue.familles')->where('parent_id', $f->id)
                ->whereRaw("translate(lower(nom), 'é', 'e') = 'general'")->value('prefixe');

            return $propre.($general ?: 'G');
        }
        $p = DB::table('catalogue.familles')->where('id', $f->parent_id)->first(['nom', 'prefixe']);

        return ($p ? ($p->prefixe ?: self::initiale($p->nom)) : '').$propre;
    }

    /** Prochaine référence libre pour ce préfixe : II001, II002… (au moins 3 chiffres). Ne réserve rien. */
    public static function prochaineReference(string $prefixe): string
    {
        $max = DB::table('catalogue.articles')
            ->whereRaw('reference ~ ?', ['^'.preg_quote($prefixe, '/').'[0-9]+$'])
            ->selectRaw('max(substring(reference from ?)::bigint) as n', [strlen($prefixe) + 1])
            ->value('n');

        return $prefixe.str_pad((string) (((int) $max) + 1), 3, '0', STR_PAD_LEFT);
    }

    /**
     * Référence à donner à un article qu'on crée maintenant. À appeler dans une transaction :
     * le verrou empêche deux créations simultanées de prendre le même numéro.
     */
    public static function reserverReference(?string $familleId): string
    {
        $prefixe = self::prefixeReference($familleId);
        DB::select('select pg_advisory_xact_lock(hashtext(?))', ['reference-article:'.$prefixe]);

        return self::prochaineReference($prefixe);
    }
}
