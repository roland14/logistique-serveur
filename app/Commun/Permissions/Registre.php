<?php

namespace App\Commun\Permissions;

/**
 * Registre des permissions déclarées par les modules (config/modules.php).
 *
 * - Une permission « par site » s'applique au périmètre de sites de l'utilisateur (ex. saisir une sortie) ;
 *   une permission « globale » ne dépend d'aucun site (ex. gérer les utilisateurs).
 * - Les rôles standards (Magasinier, Chef magasin…) sont créés au premier passage de « php artisan socle:permissions » ;
 *   l'administrateur les modifie ensuite librement. Une permission nouvelle est ajoutée aux rôles standards qui la
 *   proposent, une seule fois : une permission retirée par l'administrateur n'est jamais remise.
 */
class Registre
{
    /** @var array<string, array{code: string, module: string, libelle: string, par_site: bool}> */
    private static array $permissions = [];

    /** @var array<string, array{nom: string, description: string}> */
    private static array $rolesStandards = [];

    /** @var array<string, array<int, string>> */
    private static array $propositions = [];

    private static bool $charge = false;

    /** @param  array<int, array{0: string, 1: string, 2?: bool}>  $liste  [code, libellé, par site (vrai par défaut)] */
    public static function declarer(string $module, array $liste): void
    {
        foreach ($liste as $p) {
            self::$permissions[$p[0]] = ['code' => $p[0], 'module' => $module, 'libelle' => $p[1], 'par_site' => $p[2] ?? true];
        }
    }

    public static function roleStandard(string $code, string $nom, string $description): void
    {
        self::$rolesStandards[$code] ??= ['nom' => $nom, 'description' => $description];
    }

    public static function proposer(string $roleCode, string ...$permissions): void
    {
        self::$propositions[$roleCode] = array_values(array_unique([...(self::$propositions[$roleCode] ?? []), ...$permissions]));
    }

    public static function charger(): void
    {
        if (self::$charge) {
            return;
        }
        self::$charge = true;
        foreach (config('modules.permissions', []) as $classe) {
            $classe::declarer();
        }
    }

    /** @return array<string, array{code: string, module: string, libelle: string, par_site: bool}> */
    public static function permissions(): array
    {
        self::charger();

        return self::$permissions;
    }

    public static function existe(string $code): bool
    {
        return isset(self::permissions()[$code]);
    }

    public static function parSite(string $code): bool
    {
        return self::permissions()[$code]['par_site'] ?? true;
    }

    /** @return array<string, array{nom: string, description: string}> */
    public static function rolesStandards(): array
    {
        self::charger();

        return self::$rolesStandards;
    }

    /** @return array<int, string> */
    public static function propositions(string $roleCode): array
    {
        self::charger();

        return self::$propositions[$roleCode] ?? [];
    }
}
