<?php

namespace App\Commun\Pdf;

use App\Commun\Erreurs\ErreurMetier;

/**
 * Image à placer dans un PDF (logo de la société), sans extension graphique : JPEG tel quel, PNG décodé en flux PDF
 * (couleurs, palette, transparence). Les images PNG entrelacées ou en 16 bits sont refusées avec un message clair.
 */
final class Image
{
    public const TAILLE_MAX = 1_048_576;     // 1 Mo

    /**
     * @param  array<string, string>  $dictionnaire  entrées du dictionnaire PDF de l'image (/ColorSpace…)
     */
    private function __construct(
        public readonly int $largeur,
        public readonly int $hauteur,
        public readonly array $dictionnaire,
        public readonly string $donnees,
        public readonly ?string $masque = null,      // transparence (SMask), déjà compressée
    ) {}

    public static function depuis(string $contenu): self
    {
        if (strlen($contenu) > self::TAILLE_MAX) {
            throw ErreurMetier::regle('IMAGE_TROP_GRANDE', 'Le logo dépasse 1 Mo : réduisez-le.');
        }
        if (str_starts_with($contenu, "\xFF\xD8")) {
            return self::jpeg($contenu);
        }
        if (str_starts_with($contenu, "\x89PNG\r\n\x1A\n")) {
            return self::png($contenu);
        }
        throw ErreurMetier::regle('IMAGE_FORMAT', 'Le logo doit être une image PNG ou JPEG.');
    }

    private static function jpeg(string $contenu): self
    {
        $info = @getimagesizefromstring($contenu);
        if ($info === false) {
            throw ErreurMetier::regle('IMAGE_ILLISIBLE', 'Image JPEG illisible.');
        }
        $canaux = $info['channels'] ?? 3;
        $espace = match ($canaux) {
            1 => '/DeviceGray',
            4 => '/DeviceCMYK',
            default => '/DeviceRGB',
        };
        $dict = ['/ColorSpace' => $espace, '/BitsPerComponent' => '8', '/Filter' => '/DCTDecode'];
        if ($canaux === 4) {
            $dict['/Decode'] = '[1 0 1 0 1 0 1 0]';      // JPEG CMYK d'Adobe : valeurs inversées
        }

        return new self((int) $info[0], (int) $info[1], $dict, $contenu);
    }

    private static function png(string $contenu): self
    {
        $position = 8;
        $largeur = $hauteur = $profondeur = $type = 0;
        $entrelace = 0;
        $palette = '';
        $idat = '';
        while ($position + 8 <= strlen($contenu)) {
            $longueur = unpack('N', substr($contenu, $position, 4))[1];
            $nom = substr($contenu, $position + 4, 4);
            $morceau = substr($contenu, $position + 8, $longueur);
            $position += 12 + $longueur;
            if ($nom === 'IHDR') {
                $h = unpack('Nlargeur/Nhauteur/Cprofondeur/Ctype/Ccompression/Cfiltre/Centrelace', $morceau);
                [$largeur, $hauteur, $profondeur, $type, $entrelace] = [$h['largeur'], $h['hauteur'], $h['profondeur'], $h['type'], $h['entrelace']];
            } elseif ($nom === 'PLTE') {
                $palette = $morceau;
            } elseif ($nom === 'IDAT') {
                $idat .= $morceau;
            } elseif ($nom === 'IEND') {
                break;
            }
        }
        if ($largeur < 1 || $hauteur < 1 || $idat === '') {
            throw ErreurMetier::regle('IMAGE_ILLISIBLE', 'Image PNG illisible.');
        }
        if ($profondeur !== 8 && ! ($type === 3 && in_array($profondeur, [1, 2, 4], true))) {
            throw ErreurMetier::regle('IMAGE_FORMAT', 'Logo PNG en 16 bits : enregistrez-le en 8 bits (ou en JPEG).');
        }
        if ($entrelace !== 0) {
            throw ErreurMetier::regle('IMAGE_FORMAT', 'Logo PNG entrelacé : enregistrez-le sans entrelacement (ou en JPEG).');
        }
        $couleurs = match ($type) {
            0, 4 => 1,
            2, 6 => 3,
            3 => 1,
            default => throw ErreurMetier::regle('IMAGE_FORMAT', 'Type de PNG non pris en charge.'),
        };
        $espace = match ($type) {
            0, 4 => '/DeviceGray',
            2, 6 => '/DeviceRGB',
            3 => '[/Indexed /DeviceRGB '.(intdiv(strlen($palette), 3) - 1).' <'.bin2hex($palette).'>]',
        };
        $parametres = fn (int $c) => "<< /Predictor 15 /Colors {$c} /BitsPerComponent {$profondeur} /Columns {$largeur} >>";
        $dict = ['/ColorSpace' => $espace, '/BitsPerComponent' => (string) $profondeur, '/Filter' => '/FlateDecode',
            '/DecodeParms' => $parametres($couleurs)];
        if ($type < 4) {
            return new self($largeur, $hauteur, $dict, $idat);
        }

        // Avec transparence : séparer couleur et opacité, ligne par ligne (l'octet de filtre de chaque ligne va aux deux,
        // les filtres PNG travaillant canal par canal, chaque flux reste décodable seul).
        $brut = @gzuncompress($idat);
        if ($brut === false) {
            throw ErreurMetier::regle('IMAGE_ILLISIBLE', 'Image PNG illisible.');
        }
        $parPixel = $couleurs + 1;
        $longueurLigne = 1 + $largeur * $parPixel;
        $couleur = '';
        $alpha = '';
        for ($y = 0; $y < $hauteur; $y++) {
            $ligne = substr($brut, $y * $longueurLigne, $longueurLigne);
            $couleur .= $ligne[0];
            $alpha .= $ligne[0];
            $pixels = substr($ligne, 1);
            for ($x = 0; $x < $largeur; $x++) {
                $couleur .= substr($pixels, $x * $parPixel, $couleurs);
                $alpha .= $pixels[$x * $parPixel + $couleurs];
            }
        }
        $dict['/DecodeParms'] = $parametres($couleurs);

        return new self($largeur, $hauteur, $dict, gzcompress($couleur, 6), gzcompress($alpha, 6));
    }

    public function dictionnaireMasque(): string
    {
        return "<< /Type /XObject /Subtype /Image /Width {$this->largeur} /Height {$this->hauteur} /ColorSpace /DeviceGray "
            ."/BitsPerComponent 8 /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 1 /BitsPerComponent 8 /Columns {$this->largeur} >> "
            .'/Length '.strlen((string) $this->masque).' >>';
    }

    /** Taille (largeur, hauteur) en mm qui tient dans le cadre en gardant les proportions. */
    public function ajuster(float $largeurMax, float $hauteurMax): array
    {
        $rapport = min($largeurMax / $this->largeur, $hauteurMax / $this->hauteur);

        return [$this->largeur * $rapport, $this->hauteur * $rapport];
    }
}
