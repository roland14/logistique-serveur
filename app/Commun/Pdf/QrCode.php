<?php

namespace App\Commun\Pdf;

/**
 * Code QR (norme ISO/IEC 18004), sans dépendance : mode octets (UTF-8), correction d'erreur M (15 % du code peut être
 * abîmé), versions 1 à 10 (jusqu'à 213 octets : une adresse de page tient largement).
 *
 * matrice() renvoie les modules (true = noir), sans la zone blanche ; Pdf::qr() les dessine en vectoriel.
 */
final class QrCode
{
    /** Version => [octets de correction par bloc, [[nombre de blocs, octets de données par bloc], …]] (niveau M) */
    private const BLOCS = [
        1 => [10, [[1, 16]]], 2 => [16, [[1, 28]]], 3 => [26, [[1, 44]]], 4 => [18, [[2, 32]]], 5 => [24, [[2, 43]]],
        6 => [16, [[4, 27]]], 7 => [18, [[4, 31]]], 8 => [22, [[2, 38], [2, 39]]], 9 => [22, [[3, 36], [2, 37]]],
        10 => [26, [[4, 43], [1, 44]]],
    ];

    private const ALIGNEMENTS = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42],
        9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** @var list<int> */
    private static array $exp = [];

    /** @var list<int> */
    private static array $log = [];

    /**
     * @return list<list<bool>>|null null si le texte est trop long (plus de 213 octets)
     */
    public static function matrice(string $texte): ?array
    {
        $octets = array_values(unpack('C*', $texte) ?: []);
        $version = null;
        foreach (self::BLOCS as $v => [, $groupes]) {
            $capacite = array_sum(array_map(fn ($g) => $g[0] * $g[1], $groupes));
            $bits = 4 + ($v < 10 ? 8 : 16) + 8 * count($octets);
            if ($bits <= 8 * $capacite) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            return null;
        }
        $codewords = self::codewords($octets, $version);
        $taille = 17 + 4 * $version;
        [$base, $reserve] = self::fonctions($version, $taille);

        // Placement des données en zigzag, colonnes de 2 de droite à gauche
        $bits = [];
        foreach ($codewords as $c) {
            for ($i = 7; $i >= 0; $i--) {
                $bits[] = ($c >> $i) & 1;
            }
        }
        $donnees = $base;
        $k = 0;
        $montee = true;
        for ($x = $taille - 1; $x >= 1; $x -= 2) {
            if ($x === 6) {
                $x = 5;
            }
            for ($j = 0; $j < $taille; $j++) {
                $y = $montee ? $taille - 1 - $j : $j;
                foreach ([$x, $x - 1] as $xx) {
                    if (! $reserve[$y][$xx]) {
                        $donnees[$y][$xx] = ($bits[$k] ?? 0) === 1;
                        $k++;
                    }
                }
            }
            $montee = ! $montee;
        }

        // Le masque qui donne le moins de défauts de lecture
        $meilleur = null;
        $penalite = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $essai = self::masquer($donnees, $reserve, $m, $taille);
            self::format($essai, $m, $taille);
            self::versionInfo($essai, $version, $taille);
            $p = self::penalite($essai, $taille);
            if ($p < $penalite) {
                [$penalite, $meilleur] = [$p, $essai];
            }
        }

        return $meilleur;
    }

    /** @return list<int> octets de données et de correction, entrelacés */
    private static function codewords(array $octets, int $version): array
    {
        [$ec, $groupes] = self::BLOCS[$version];
        $capacite = array_sum(array_map(fn ($g) => $g[0] * $g[1], $groupes));
        $flux = '0100'.str_pad(decbin(count($octets)), $version < 10 ? 8 : 16, '0', STR_PAD_LEFT);
        foreach ($octets as $o) {
            $flux .= str_pad(decbin($o), 8, '0', STR_PAD_LEFT);
        }
        $flux .= str_repeat('0', min(4, 8 * $capacite - strlen($flux)));
        $flux .= str_repeat('0', (8 - strlen($flux) % 8) % 8);
        $donnees = array_map('bindec', str_split($flux, 8));
        for ($i = 0; count($donnees) < $capacite; $i++) {
            $donnees[] = $i % 2 === 0 ? 0xEC : 0x11;
        }

        $blocs = [];
        $position = 0;
        foreach ($groupes as [$nombre, $longueur]) {
            for ($b = 0; $b < $nombre; $b++) {
                $bloc = array_slice($donnees, $position, $longueur);
                $position += $longueur;
                $blocs[] = [$bloc, self::correction($bloc, $ec)];
            }
        }
        $resultat = [];
        $max = max(array_map(fn ($b) => count($b[0]), $blocs));
        for ($i = 0; $i < $max; $i++) {
            foreach ($blocs as [$d]) {
                if (isset($d[$i])) {
                    $resultat[] = $d[$i];
                }
            }
        }
        for ($i = 0; $i < $ec; $i++) {
            foreach ($blocs as [, $c]) {
                $resultat[] = $c[$i];
            }
        }

        return $resultat;
    }

    /** Reed-Solomon sur GF(256), polynôme 0x11D. */
    private static function correction(array $donnees, int $n): array
    {
        if (self::$exp === []) {
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                self::$exp[$i] = $x;
                self::$log[$x] = $i;
                $x <<= 1;
                if ($x & 0x100) {
                    $x ^= 0x11D;
                }
            }
            for ($i = 255; $i < 512; $i++) {
                self::$exp[$i] = self::$exp[$i - 255];
            }
        }
        $generateur = [1];
        for ($i = 0; $i < $n; $i++) {
            $suivant = array_fill(0, count($generateur) + 1, 0);
            foreach ($generateur as $j => $g) {
                $suivant[$j] ^= $g;
                $suivant[$j + 1] ^= $g === 0 ? 0 : self::$exp[self::$log[$g] + $i];
            }
            $generateur = $suivant;
        }
        $reste = array_merge($donnees, array_fill(0, $n, 0));
        for ($i = 0; $i < count($donnees); $i++) {
            $coef = $reste[$i];
            if ($coef !== 0) {
                foreach ($generateur as $j => $g) {
                    if ($g !== 0) {
                        $reste[$i + $j] ^= self::$exp[self::$log[$g] + self::$log[$coef]];
                    }
                }
            }
        }

        return array_slice($reste, count($donnees));
    }

    /** Motifs fixes (repères, synchronisation, alignement) et zones réservées (format, version). */
    private static function fonctions(int $version, int $taille): array
    {
        $m = array_fill(0, $taille, array_fill(0, $taille, false));
        $r = array_fill(0, $taille, array_fill(0, $taille, false));
        $poser = function (int $x, int $y, bool $noir) use (&$m, &$r, $taille) {
            if ($x >= 0 && $y >= 0 && $x < $taille && $y < $taille) {
                $m[$y][$x] = $noir;
                $r[$y][$x] = true;
            }
        };
        foreach ([[0, 0], [$taille - 7, 0], [0, $taille - 7]] as [$ox, $oy]) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $dedans = $dx >= 0 && $dx <= 6 && $dy >= 0 && $dy <= 6;
                    $noir = $dedans && ($dx === 0 || $dx === 6 || $dy === 0 || $dy === 6 || ($dx >= 2 && $dx <= 4 && $dy >= 2 && $dy <= 4));
                    $poser($ox + $dx, $oy + $dy, $noir);
                }
            }
        }
        for ($i = 8; $i < $taille - 8; $i++) {
            $poser($i, 6, $i % 2 === 0);
            $poser(6, $i, $i % 2 === 0);
        }
        $positions = self::ALIGNEMENTS[$version];
        $dernier = count($positions) - 1;
        foreach ($positions as $i => $cy) {
            foreach ($positions as $j => $cx) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $dernier) || ($i === $dernier && $j === 0)) {
                    continue;                                   // sur un repère de coin
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $poser($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        // Zones de format (remplies ensuite) et module toujours noir
        for ($i = 0; $i < 9; $i++) {
            $poser($i, 8, false);
            $poser(8, $i, false);
        }
        for ($i = 0; $i < 8; $i++) {
            $poser($taille - 1 - $i, 8, false);
            $poser(8, $taille - 1 - $i, false);
        }
        $poser(8, $taille - 8, true);
        if ($version >= 7) {
            for ($i = 0; $i < 6; $i++) {
                for ($j = 0; $j < 3; $j++) {
                    $poser($i, $taille - 11 + $j, false);
                    $poser($taille - 11 + $j, $i, false);
                }
            }
        }

        return [$m, $r];
    }

    private static function masquer(array $m, array $reserve, int $masque, int $taille): array
    {
        for ($y = 0; $y < $taille; $y++) {
            for ($x = 0; $x < $taille; $x++) {
                if ($reserve[$y][$x]) {
                    continue;
                }
                $inverser = match ($masque) {
                    0 => ($y + $x) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($y + $x) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => ($y * $x) % 2 + ($y * $x) % 3 === 0,
                    6 => (($y * $x) % 2 + ($y * $x) % 3) % 2 === 0,
                    7 => (($y + $x) % 2 + ($y * $x) % 3) % 2 === 0,
                };
                if ($inverser) {
                    $m[$y][$x] = ! $m[$y][$x];
                }
            }
        }

        return $m;
    }

    /** Informations de format : niveau M (00) + masque, BCH(15,5), masque 0x5412. */
    private static function format(array &$m, int $masque, int $taille): void
    {
        $donnees = (0b00 << 3) | $masque;
        $reste = $donnees << 10;
        for ($i = 14; $i >= 10; $i--) {
            if ($reste & (1 << $i)) {
                $reste ^= 0x537 << ($i - 10);
            }
        }
        $bits = (($donnees << 10) | $reste) ^ 0x5412;
        $bit = fn (int $i) => (($bits >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $m[$i][8] = $bit($i);
        }
        $m[7][8] = $bit(6);
        $m[8][8] = $bit(7);
        $m[8][7] = $bit(8);
        for ($i = 9; $i < 15; $i++) {
            $m[8][14 - $i] = $bit($i);
        }
        for ($i = 0; $i < 8; $i++) {
            $m[8][$taille - 1 - $i] = $bit($i);
        }
        for ($i = 8; $i < 15; $i++) {
            $m[$taille - 15 + $i][8] = $bit($i);
        }
        $m[$taille - 8][8] = true;
    }

    /** Informations de version (7 et plus) : BCH(18,6), polynôme 0x1F25. */
    private static function versionInfo(array &$m, int $version, int $taille): void
    {
        if ($version < 7) {
            return;
        }
        $reste = $version << 12;
        for ($i = 17; $i >= 12; $i--) {
            if ($reste & (1 << $i)) {
                $reste ^= 0x1F25 << ($i - 12);
            }
        }
        $bits = ($version << 12) | $reste;
        for ($i = 0; $i < 18; $i++) {
            $noir = (($bits >> $i) & 1) === 1;
            $a = intdiv($i, 3);
            $b = $taille - 11 + $i % 3;
            $m[$b][$a] = $noir;
            $m[$a][$b] = $noir;
        }
    }

    /** Pénalités de la norme (règles 1 à 4) : on garde le masque le plus lisible. */
    private static function penalite(array $m, int $taille): int
    {
        $p = 0;
        for ($pass = 0; $pass < 2; $pass++) {
            for ($i = 0; $i < $taille; $i++) {
                $suite = 1;
                $ligne = [];
                for ($j = 0; $j < $taille; $j++) {
                    $ligne[] = $pass === 0 ? $m[$i][$j] : $m[$j][$i];
                }
                for ($j = 1; $j < $taille; $j++) {
                    if ($ligne[$j] === $ligne[$j - 1]) {
                        $suite++;
                        if ($suite === 5) {
                            $p += 3;
                        } elseif ($suite > 5) {
                            $p++;
                        }
                    } else {
                        $suite = 1;
                    }
                }
                $chaine = implode('', array_map(fn ($b) => $b ? '1' : '0', $ligne));
                $p += 40 * (substr_count($chaine, '10111010000') + substr_count($chaine, '00001011101'));
            }
        }
        for ($y = 0; $y < $taille - 1; $y++) {
            for ($x = 0; $x < $taille - 1; $x++) {
                $c = $m[$y][$x];
                if ($m[$y][$x + 1] === $c && $m[$y + 1][$x] === $c && $m[$y + 1][$x + 1] === $c) {
                    $p += 3;
                }
            }
        }
        $noirs = 0;
        foreach ($m as $ligne) {
            $noirs += count(array_filter($ligne));
        }
        $p += 10 * intdiv(abs($noirs * 20 - $taille * $taille * 10), $taille * $taille);

        return $p;
    }
}
