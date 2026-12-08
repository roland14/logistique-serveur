<?php

namespace App\Commun\Pdf;

/**
 * Nombres et montants écrits en toutes lettres, en français (« Arrêté le présent bon de commande à la somme de… »).
 * Orthographe traditionnelle : quatre-vingts, deux cents, deux cent mille, soixante et onze, mille invariable.
 */
final class Lettres
{
    private const UNITES = ['zéro', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze',
        'treize', 'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];

    private const DIZAINES = [2 => 'vingt', 3 => 'trente', 4 => 'quarante', 5 => 'cinquante', 6 => 'soixante'];

    public static function nombre(int $n): string
    {
        if ($n < 0) {
            return 'moins '.self::nombre(-$n);
        }
        if ($n === 0) {
            return 'zéro';
        }
        $morceaux = [];
        foreach ([[1_000_000_000_000, 'billion'], [1_000_000_000, 'milliard'], [1_000_000, 'million']] as [$valeur, $nom]) {
            $q = intdiv($n, $valeur);
            if ($q > 0) {
                $morceaux[] = self::nombre($q).' '.$nom.($q > 1 ? 's' : '');
                $n %= $valeur;
            }
        }
        $milliers = intdiv($n, 1000);
        if ($milliers > 0) {
            $morceaux[] = $milliers === 1 ? 'mille' : self::moinsDeMille($milliers, false).' mille';
        }
        if (($reste = $n % 1000) > 0) {
            $morceaux[] = self::moinsDeMille($reste, true);
        }

        return implode(' ', $morceaux);
    }

    /** « deux millions cinq cent mille francs CFA », « mille deux cent cinquante euros et 50 centimes »… */
    public static function montant(float $montant, string $devise = 'XAF'): string
    {
        $entier = (int) floor(abs($montant) + 1e-9);
        $centimes = (int) round((abs($montant) - $entier) * 100);
        $nomDevise = match (strtoupper($devise)) {
            'XAF', 'XOF' => 'francs CFA',
            'EUR' => $entier > 1 ? 'euros' : 'euro',
            'USD' => $entier > 1 ? 'dollars américains' : 'dollar américain',
            default => strtoupper($devise),
        };
        // « un million de francs » : « de » après million(s) / milliard(s) quand rien ne suit
        $lettres = self::nombre($entier);
        $de = preg_match('/(million|milliard|billion)s?$/u', $lettres) ? ' de' : '';
        $texte = "{$lettres}{$de} {$nomDevise}";
        if ($centimes > 0) {
            $texte .= ' et '.self::nombre($centimes).' centime'.($centimes > 1 ? 's' : '');
        }

        return ($montant < 0 ? 'moins ' : '').$texte;
    }

    private static function moinsDeMille(int $n, bool $final): string
    {
        $centaines = intdiv($n, 100);
        $reste = $n % 100;
        $morceaux = [];
        if ($centaines === 1) {
            $morceaux[] = 'cent';
        } elseif ($centaines > 1) {
            $morceaux[] = self::UNITES[$centaines].' cent'.($reste === 0 && $final ? 's' : '');
        }
        if ($reste > 0) {
            $texte = self::moinsDeCent($reste);
            $morceaux[] = ! $final && $reste === 80 ? 'quatre-vingt' : $texte;
        }

        return implode(' ', $morceaux);
    }

    private static function moinsDeCent(int $n): string
    {
        if ($n < 20) {
            return self::UNITES[$n];
        }
        $d = intdiv($n, 10);
        $u = $n % 10;
        if ($d === 7) {
            return 'soixante'.($u === 1 ? ' et ' : '-').self::UNITES[10 + $u];
        }
        if ($d === 8) {
            return $u === 0 ? 'quatre-vingts' : 'quatre-vingt-'.self::UNITES[$u];
        }
        if ($d === 9) {
            return 'quatre-vingt-'.self::UNITES[10 + $u];
        }
        $base = self::DIZAINES[$d];

        return match ($u) {
            0 => $base,
            1 => "{$base} et un",
            default => "{$base}-".self::UNITES[$u],
        };
    }
}
