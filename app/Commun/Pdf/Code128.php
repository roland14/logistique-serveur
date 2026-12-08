<?php

namespace App\Commun\Pdf;

use InvalidArgumentException;

/**
 * Code-barres Code 128 (lisible par toutes les douchettes du marché).
 * Jeu B pour le texte, jeu C pour les longues suites de chiffres (code plus court) ; caractère de contrôle modulo 103.
 */
final class Code128
{
    /** Largeurs alternées barre / espace de chaque symbole (0 à 106), en modules. */
    private const MOTIFS = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112',
    ];

    private const DEBUT_B = 104;

    private const DEBUT_C = 105;

    private const VERS_B = 100;

    private const VERS_C = 99;

    private const FIN = 106;

    /** Le texte peut-il être codé ? (caractères ASCII imprimables seulement, 80 au plus) */
    public static function codable(string $texte): bool
    {
        return $texte !== '' && strlen($texte) <= 80 && preg_match('/^[\x20-\x7E]+$/', $texte) === 1;
    }

    /**
     * Suite des largeurs (barre, espace, barre…) en modules, zones blanches non comprises.
     *
     * @return list<int>
     */
    public static function largeurs(string $texte): array
    {
        if (! self::codable($texte)) {
            throw new InvalidArgumentException("Texte impossible à coder en Code 128 : « {$texte} ».");
        }
        $largeurs = [];
        foreach (self::symboles($texte) as $s) {
            foreach (str_split(self::MOTIFS[$s]) as $l) {
                $largeurs[] = (int) $l;
            }
        }

        return $largeurs;
    }

    /** Nombre total de modules (hors zones blanches). */
    public static function modules(string $texte): int
    {
        return array_sum(self::largeurs($texte));
    }

    /** @return list<int> symboles, contrôle et fin compris */
    public static function symboles(string $texte): array
    {
        $n = strlen($texte);
        $chiffres = fn (int $i): int => strspn($texte, '0123456789', $i);
        $jeuC = ($d = $chiffres(0)) >= 4 && ($d === $n || $d >= 6) || ($d === $n && $d >= 2 && $d % 2 === 0);
        $symboles = [$jeuC ? self::DEBUT_C : self::DEBUT_B];
        $i = 0;
        while ($i < $n) {
            if ($jeuC) {
                if ($chiffres($i) >= 2) {
                    $symboles[] = (int) substr($texte, $i, 2);
                    $i += 2;
                    continue;
                }
                $symboles[] = self::VERS_B;
                $jeuC = false;
                continue;
            }
            // Passer en jeu C pour une suite d'au moins 6 chiffres (ou 4 en fin de texte) : on code un nombre pair de chiffres
            $d = $chiffres($i);
            if ($d >= 6 || ($d >= 4 && $i + $d === $n)) {
                if ($d % 2 === 1) {
                    $symboles[] = ord($texte[$i]) - 32;
                    $i++;
                }
                $symboles[] = self::VERS_C;
                $jeuC = true;
                continue;
            }
            $symboles[] = ord($texte[$i]) - 32;
            $i++;
        }
        $controle = $symboles[0];
        foreach (array_slice($symboles, 1) as $k => $s) {
            $controle += ($k + 1) * $s;
        }
        $symboles[] = $controle % 103;
        $symboles[] = self::FIN;

        return $symboles;
    }
}
