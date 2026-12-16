<?php

namespace App\Commun\Pdf;

/**
 * Petit générateur de PDF, sans dépendance : pages A4, polices Helvetica et Helvetica gras (accents français compris),
 * texte, traits, rectangles (en gris ou en couleur), filigrane, images (logo PNG ou JPEG), codes-barres Code 128 et
 * codes QR vectoriels (nets à toutes les tailles d'impression).
 *
 * Toutes les mesures sont en millimètres, l'origine en haut à gauche de la page ; « y » d'un texte est le haut de la ligne.
 */
final class Pdf
{
    private const PT = 72 / 25.4;          // points par millimètre

    public readonly float $largeur;

    public readonly float $hauteur;

    /** @var list<array{fond: string, flux: string}> */
    private array $pages = [];

    private int $courante = -1;

    /** @var array<string, Image> images utilisées (une seule copie dans le fichier, même sur 50 pages) */
    private array $images = [];

    public function __construct(string $orientation = 'P', private readonly string $titre = '', private readonly string $auteur = '')
    {
        [$this->largeur, $this->hauteur] = $orientation === 'L' ? [297.0, 210.0] : [210.0, 297.0];
    }

    // ------------------------------------------------------------------ pages

    public function nouvellePage(): int
    {
        $this->pages[] = ['fond' => '', 'flux' => ''];
        $this->courante = count($this->pages) - 1;

        return $this->courante + 1;
    }

    /** Numéro (à partir de 1) de la page courante. */
    public function page(): int
    {
        return $this->courante + 1;
    }

    public function nombrePages(): int
    {
        return count($this->pages);
    }

    /** Revenir sur une page déjà commencée (pour écrire les pieds de page « Page 1 / 3 » à la fin). */
    public function allerPage(int $numero): void
    {
        $this->courante = max(0, min($numero, count($this->pages)) - 1);
    }

    // ------------------------------------------------------------------ texte

    /** Texte en Windows-1252 : c'est l'encodage des polices standard du PDF (WinAnsi). */
    public static function encoder(string $texte): string
    {
        $texte = strtr($texte, ["\u{202F}" => ' ', "\u{2009}" => ' ', "\u{2007}" => ' ', "\u{2212}" => '-', "\u{2010}" => '-',
            "\u{2011}" => '-', "\t" => ' ', "\r" => '', "\n" => ' ']);
        $texte = preg_replace('/[\x00-\x1F\x7F]/u', '', $texte) ?? '';

        return mb_convert_encoding($texte, 'Windows-1252', 'UTF-8');
    }

    /** Largeur du texte en millimètres. */
    public function largeurTexte(string $texte, float $taille, bool $gras = false): float
    {
        $table = $gras ? Polices::HELVETICA_GRAS : Polices::HELVETICA;
        $total = 0;
        foreach (unpack('C*', self::encoder($texte)) ?: [] as $code) {
            $total += $table[$code];
        }

        return $total * $taille / 1000 / self::PT;
    }

    /** Hauteur d'une ligne de texte (interligne compris), en millimètres. */
    public static function interligne(float $taille): float
    {
        return $taille * 1.22 / self::PT;
    }

    /**
     * Texte sur une ligne. $alignement : G (gauche), C (centré, sur $largeur), D (droite, sur $largeur).
     * Le texte trop long pour $largeur est raccourci avec « … ».
     */
    public function texte(float $x, float $y, string $texte, float $taille = 9, bool $gras = false, string $alignement = 'G',
                          ?float $largeur = null, float $gris = 0, ?string $couleur = null): void
    {
        if ($texte === '') {
            return;
        }
        if ($largeur !== null && $this->largeurTexte($texte, $taille, $gras) > $largeur) {
            $texte = $this->raccourcir($texte, $largeur, $taille, $gras);
        }
        $l = $this->largeurTexte($texte, $taille, $gras);
        if ($largeur !== null && $alignement === 'C') {
            $x += ($largeur - $l) / 2;
        } elseif ($largeur !== null && $alignement === 'D') {
            $x += $largeur - $l;
        }
        $ligneDeBase = $y + $taille * 0.8 / self::PT;
        $teinte = $couleur !== null ? self::rgb($couleur, 'rg').' ' : ($gris > 0 ? sprintf('%.3F g ', $gris) : '');
        $this->ecrire(sprintf('q %sBT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET Q', $teinte, $gras ? 'F2' : 'F1', $taille,
            $x * self::PT, ($this->hauteur - $ligneDeBase) * self::PT, self::echapper(self::encoder($texte))));
    }

    public function raccourcir(string $texte, float $largeur, float $taille, bool $gras = false): string
    {
        if ($this->largeurTexte($texte, $taille, $gras) <= $largeur) {
            return $texte;
        }
        while ($texte !== '' && $this->largeurTexte($texte.'…', $taille, $gras) > $largeur) {
            $texte = mb_substr($texte, 0, -1);
        }

        return rtrim($texte).'…';
    }

    /**
     * Coupe un texte en lignes qui tiennent dans $largeur (mots entiers si possible ; les retours à la ligne sont respectés).
     *
     * @return list<string>
     */
    public function couper(string $texte, float $largeur, float $taille, bool $gras = false): array
    {
        $lignes = [];
        foreach (preg_split('/\R/u', trim($texte)) ?: [] as $paragraphe) {
            $courante = '';
            foreach (preg_split('/ +/u', trim($paragraphe)) ?: [] as $mot) {
                $essai = $courante === '' ? $mot : "{$courante} {$mot}";
                if ($this->largeurTexte($essai, $taille, $gras) <= $largeur) {
                    $courante = $essai;
                    continue;
                }
                if ($courante !== '') {
                    $lignes[] = $courante;
                }
                // Mot plus long que la ligne (numéro de série, référence) : on le coupe où il faut
                while ($this->largeurTexte($mot, $taille, $gras) > $largeur && mb_strlen($mot) > 1) {
                    $n = mb_strlen($mot) - 1;
                    while ($n > 1 && $this->largeurTexte(mb_substr($mot, 0, $n), $taille, $gras) > $largeur) {
                        $n--;
                    }
                    $lignes[] = mb_substr($mot, 0, $n);
                    $mot = mb_substr($mot, $n);
                }
                $courante = $mot;
            }
            $lignes[] = $courante;
        }

        return $lignes === [] ? [''] : $lignes;
    }

    // ------------------------------------------------------------------ dessin

    public function ligne(float $x1, float $y1, float $x2, float $y2, float $epaisseur = 0.2, float $gris = 0, ?string $couleur = null): void
    {
        $this->ecrire(sprintf('q %s %.2F w %.2F %.2F m %.2F %.2F l S Q', $couleur !== null ? self::rgb($couleur, 'RG') : sprintf('%.3F G', $gris),
            $epaisseur * self::PT,
            $x1 * self::PT, ($this->hauteur - $y1) * self::PT, $x2 * self::PT, ($this->hauteur - $y2) * self::PT));
    }

    /** Rectangle : $remplissage = niveau de gris (0 noir, 1 blanc) ou null pour ne pas remplir. */
    public function rectangle(float $x, float $y, float $l, float $h, ?float $remplissage = null, bool $trait = true,
                              float $epaisseur = 0.2): void
    {
        if ($remplissage === null && ! $trait) {
            return;
        }
        $operation = match (true) {
            $remplissage !== null && $trait => 'B',
            $remplissage !== null => 'f',
            default => 'S',
        };
        $this->ecrire(sprintf('q %s%.2F w %.2F %.2F %.2F %.2F re %s Q', $remplissage !== null ? sprintf('%.3F g ', $remplissage) : '',
            $epaisseur * self::PT, $x * self::PT, ($this->hauteur - $y - $h) * self::PT, $l * self::PT, $h * self::PT, $operation));
    }

    /** Rectangle plein d'une couleur (#RRGGBB) : bandeau, liseré. */
    public function aplat(float $x, float $y, float $l, float $h, string $couleur): void
    {
        $this->ecrire(sprintf('q %s %.2F %.2F %.2F %.2F re f Q', self::rgb($couleur, 'rg'), $x * self::PT,
            ($this->hauteur - $y - $h) * self::PT, $l * self::PT, $h * self::PT));
    }

    /** Image (logo) dans le cadre ($x, $y, $l, $h), en mm : l'appelant garde les proportions (Image::ajuster). */
    public function image(float $x, float $y, float $l, float $h, Image $image): void
    {
        $cle = array_search($image, $this->images, true);
        if ($cle === false) {
            $cle = 'Im'.(count($this->images) + 1);
            $this->images[$cle] = $image;
        }
        $this->ecrire(sprintf('q %.3F 0 0 %.3F %.3F %.3F cm /%s Do Q', $l * self::PT, $h * self::PT, $x * self::PT,
            ($this->hauteur - $y - $h) * self::PT, $cle));
    }

    /**
     * Code QR carré de $taille mm en ($x, $y), zone blanche non comprise (laisser 2 mm autour).
     * Renvoie false (sans rien dessiner) si le texte est trop long pour un code QR.
     */
    public function qr(float $x, float $y, float $taille, string $texte): bool
    {
        $m = QrCode::matrice($texte);
        if ($m === null) {
            return false;
        }
        $module = $taille / count($m);
        $rectangles = '';
        foreach ($m as $ligne => $modules) {
            $debut = null;
            foreach ([...$modules, false] as $colonne => $noir) {        // modules noirs voisins : un seul rectangle
                if ($noir && $debut === null) {
                    $debut = $colonne;
                } elseif (! $noir && $debut !== null) {
                    $rectangles .= sprintf('%.3F %.3F %.3F %.3F re ', ($x + $debut * $module) * self::PT,
                        ($this->hauteur - $y - ($ligne + 1) * $module) * self::PT, ($colonne - $debut) * $module * self::PT, $module * self::PT);
                    $debut = null;
                }
            }
        }
        $this->ecrire("q 0 g {$rectangles}f Q");

        return true;
    }

    /** Grand texte en diagonale, gris clair, sous le contenu de la page (ANNULÉ, DUPLICATA, PROJET…). */
    public function filigrane(string $texte, float $taille = 80, float $gris = 0.86): void
    {
        $l = $this->largeurTexte($texte, $taille, true) * self::PT;
        $angle = atan2($this->hauteur, $this->largeur);
        [$cos, $sin] = [cos($angle), sin($angle)];
        $cx = $this->largeur / 2 * self::PT;
        $cy = $this->hauteur / 2 * self::PT;
        $demiHauteur = $taille * 0.35;
        $x = $cx - $l / 2 * $cos + $demiHauteur * $sin;
        $y = $cy - $l / 2 * $sin - $demiHauteur * $cos;
        $this->pages[$this->courante]['fond'] .= sprintf("q %.3F g BT /F2 %.2F Tf %.5F %.5F %.5F %.5F %.2F %.2F Tm (%s) Tj ET Q\n",
            $gris, $taille, $cos, $sin, -$sin, $cos, $x, $y, self::echapper(self::encoder($texte)));
    }

    /**
     * Code-barres Code 128 dans le cadre ($x, $y, $largeur, $hauteur), zones blanches comprises.
     * Renvoie false (sans rien dessiner) si le texte ne peut pas être codé.
     */
    public function codeBarres(float $x, float $y, float $largeur, float $hauteur, string $valeur): bool
    {
        if (! Code128::codable($valeur)) {
            return false;
        }
        $largeurs = Code128::largeurs($valeur);
        $module = $largeur / (array_sum($largeurs) + 20);            // 10 modules de zone blanche de chaque côté
        $position = $x + 10 * $module;
        $rectangles = '';
        foreach ($largeurs as $i => $l) {
            if ($i % 2 === 0) {
                $rectangles .= sprintf('%.3F %.3F %.3F %.3F re ', $position * self::PT, ($this->hauteur - $y - $hauteur) * self::PT,
                    $l * $module * self::PT, $hauteur * self::PT);
            }
            $position += $l * $module;
        }
        $this->ecrire("q 0 g {$rectangles}f Q");

        return true;
    }

    // ------------------------------------------------------------------ sortie

    /** Le fichier PDF complet. */
    public function rendu(): string
    {
        if ($this->pages === []) {
            $this->nouvellePage();
        }
        $objets = [];
        $objets[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objets[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objets[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        $objets[5] = sprintf('<< /Producer %s /Title %s /Author %s /CreationDate (D:%s) >>', self::texteInfo('Logistique Congo Telecom'),
            self::texteInfo($this->titre), self::texteInfo($this->auteur), gmdate('YmdHis').'Z');
        $boite = sprintf('[0 0 %.2F %.2F]', $this->largeur * self::PT, $this->hauteur * self::PT);
        $enfants = [];
        $numero = 6;
        // Images : un objet par image (et un pour sa transparence), partagé par toutes les pages
        $xobjets = '';
        foreach ($this->images as $cle => $img) {
            $masque = '';
            if ($img->masque !== null) {
                $objets[$numero] = $img->dictionnaireMasque()."\nstream\n{$img->masque}\nendstream";
                $masque = " /SMask {$numero} 0 R";
                $numero++;
            }
            $dict = '';
            foreach ($img->dictionnaire as $k => $v) {
                $dict .= " {$k} {$v}";
            }
            $objets[$numero] = "<< /Type /XObject /Subtype /Image /Width {$img->largeur} /Height {$img->hauteur}{$dict}{$masque} /Length "
                .strlen($img->donnees)." >>\nstream\n{$img->donnees}\nendstream";
            $xobjets .= "/{$cle} {$numero} 0 R ";
            $numero++;
        }
        $ressourcesImages = $xobjets !== '' ? " /XObject << {$xobjets}>>" : '';
        foreach ($this->pages as $p) {

            $contenu = $p['fond'].$p['flux'];
            $filtre = '';
            if (function_exists('gzcompress')) {
                $contenu = gzcompress($contenu, 6);
                $filtre = ' /Filter /FlateDecode';
            }
            $objets[$numero] = "<< /Type /Page /Parent 2 0 R /MediaBox {$boite} /Resources << /Font << /F1 3 0 R /F2 4 0 R >>{$ressourcesImages} >> "
                .'/Contents '.($numero + 1).' 0 R >>';
            $objets[$numero + 1] = '<< /Length '.strlen($contenu).$filtre." >>\nstream\n{$contenu}\nendstream";
            $enfants[] = "{$numero} 0 R";
            $numero += 2;
        }
        $objets[2] = '<< /Type /Pages /Kids ['.implode(' ', $enfants).'] /Count '.count($enfants).' >>';
        ksort($objets);

        $sortie = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $positions = [];
        foreach ($objets as $n => $corps) {
            $positions[$n] = strlen($sortie);
            $sortie .= "{$n} 0 obj\n{$corps}\nendobj\n";
        }
        $xref = strlen($sortie);
        $sortie .= 'xref'."\n0 ".(count($objets) + 1)."\n0000000000 65535 f \n";
        foreach ($positions as $position) {
            $sortie .= sprintf("%010d 00000 n \n", $position);
        }

        return $sortie.'trailer'."\n<< /Size ".(count($objets) + 1)." /Root 1 0 R /Info 5 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    // ------------------------------------------------------------------ outils

    private function ecrire(string $operation): void
    {
        if ($this->courante < 0) {
            $this->nouvellePage();
        }
        $this->pages[$this->courante]['flux'] .= $operation."\n";
    }

    /** « #1E3A8A » → « 0.118 0.227 0.541 rg » (RG pour les traits). Couleur invalide : noir. */
    private static function rgb(string $hex, string $operateur): string
    {
        $hex = ltrim(trim($hex), '#');
        if (! preg_match('/^[0-9a-fA-F]{6}$/', $hex)) {
            $hex = '000000';
        }

        return sprintf('%.3F %.3F %.3F %s', hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255, $operateur);
    }

    private static function echapper(string $texte): string
    {
        return strtr($texte, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }

    /** Chaîne d'information du document (titre, auteur) en UTF-16 : accents conservés dans les propriétés du fichier. */
    private static function texteInfo(string $texte): string
    {
        return '<FEFF'.strtoupper(bin2hex(mb_convert_encoding($texte, 'UTF-16BE', 'UTF-8'))).'>';
    }
}
