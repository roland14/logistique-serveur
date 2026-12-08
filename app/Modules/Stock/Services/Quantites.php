<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;

/**
 * Les quantités sont calculées en millièmes entiers (2,5 m = 2500), jamais en nombres à virgule flottante :
 * pas d'erreur d'arrondi dans les soldes. La base les garde en numeric(14, 3).
 */
class Quantites
{
    /** « 2.5 », 2.5 ou « 2.500 » -> 2500 */
    public static function milliemes(string|int|float $valeur): int
    {
        $texte = self::texteBrut($valeur);
        [$entier, $decimales] = array_pad(explode('.', ltrim($texte, '+')), 2, '');

        return ((int) $entier) * 1000 + (int) str_pad(substr($decimales, 0, 3), 3, '0');
    }

    /** Nombre de décimales réellement saisies : « 2.50 » -> 1. */
    public static function decimales(string|int|float $valeur): int
    {
        $texte = self::texteBrut($valeur);
        if (! str_contains($texte, '.')) {
            return 0;
        }

        return strlen(rtrim(explode('.', $texte)[1], '0'));
    }

    /** 2500 -> « 2.500 » (pour la base de données). */
    public static function versBase(int $milliemes): string
    {
        return sprintf('%d.%03d', intdiv($milliemes, 1000), $milliemes % 1000);
    }

    /** « 2.500 » (base) -> 2.5 (pour les réponses JSON). */
    public static function nombre(string|int|float|null $valeur): float
    {
        return round((float) $valeur, 3);
    }

    /** 2500 -> « 2,5 » (pour les messages). */
    public static function texte(int $milliemes): string
    {
        $t = rtrim(rtrim(self::versBase($milliemes), '0'), '.');

        return str_replace('.', ',', $t);
    }

    /** Vérifie que la quantité respecte les décimales de l'unité (0 : entiers seulement). */
    public static function controler(string|int|float $valeur, int $decimalesUnite, string $reference, string $unite): int
    {
        $n = self::decimales($valeur);
        if ($n > $decimalesUnite) {
            if ($decimalesUnite === 0) {
                throw ErreurMetier::regle('QUANTITE_ENTIERE', "{$reference} : l'unité {$unite} n'accepte que des quantités entières.");
            }
            throw ErreurMetier::regle('TROP_DE_DECIMALES', "{$reference} : {$decimalesUnite} décimale(s) au plus pour l'unité {$unite}.");
        }
        $m = self::milliemes($valeur);
        if ($m <= 0) {
            throw ErreurMetier::regle('QUANTITE_INVALIDE', "{$reference} : la quantité doit être supérieure à zéro.");
        }

        return $m;
    }

    /**
     * Quantité signée (ajustements) : -2.5 -> [-1, « 2.5 »]. La valeur absolue est contrôlée ensuite comme une quantité.
     *
     * @return array{0: int, 1: string}
     */
    public static function signe(string|int|float $valeur): array
    {
        $texte = self::texteBrut($valeur);

        return str_starts_with($texte, '-') ? [-1, substr($texte, 1)] : [1, ltrim($texte, '+')];
    }

    private static function texteBrut(string|int|float $valeur): string
    {
        // Un nombre JSON 2.5 arrive en float : sa forme la plus courte (« 2.5 ») est celle saisie.
        $texte = is_float($valeur) ? rtrim(rtrim(sprintf('%.6F', $valeur), '0'), '.') : trim((string) $valeur);

        return str_replace(',', '.', $texte);
    }
}
