<?php

namespace Tests\Unit\Pdf;

use App\Commun\Pdf\Code128;
use App\Commun\Pdf\Feuille;
use App\Commun\Pdf\Format;
use App\Commun\Pdf\Lettres;
use App\Commun\Pdf\Pdf;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;

/** Générateur de PDF, codes-barres et écriture des nombres : sans base de données, ces tests sont instantanés. */
class PdfTest extends TestCase
{
    /** Relit un code-barres (largeurs → symboles → texte) pour vérifier ce qu'une douchette lirait. */
    private static function relire(array $largeurs): string
    {
        $motifs = (new ReflectionClassConstant(Code128::class, 'MOTIFS'))->getValue();
        $symboles = [];
        for ($i = 0; $i < count($largeurs) - 7; $i += 6) {
            $symboles[] = array_search(implode('', array_slice($largeurs, $i, 6)), $motifs, true);
        }
        self::assertSame('2331112', implode('', array_slice($largeurs, -7)), 'Symbole de fin');
        $controle = array_pop($symboles);
        $somme = $symboles[0];
        foreach (array_slice($symboles, 1) as $k => $s) {
            $somme += ($k + 1) * $s;
        }
        self::assertSame($somme % 103, $controle, 'Caractère de contrôle');

        $jeuC = $symboles[0] === 105;
        $texte = '';
        foreach (array_slice($symboles, 1) as $s) {
            if ($s === 99 || $s === 100) {
                $jeuC = $s === 99;
                continue;
            }
            $texte .= $jeuC ? sprintf('%02d', $s) : chr($s + 32);
        }

        return $texte;
    }

    public function test_code_128(): void
    {
        foreach (['BE-BZV-26-00001', 'ONT-HG8245H', '1234567890', '12345', 'SN48575443A1B2C3', 'BZV/A-01-02', 'A1', '7', 'X 123456 Y'] as $valeur) {
            $this->assertSame($valeur, self::relire(Code128::largeurs($valeur)), $valeur);
        }
        // Les longues suites de chiffres sont codées en jeu C : code plus court
        $this->assertLessThan(Code128::modules('ABCDEFGHIJKLMNOPQRST'), Code128::modules('12345678901234567890'));
        $this->assertFalse(Code128::codable('Câble'));
        $this->assertFalse(Code128::codable(''));
    }

    public function test_nombres_en_lettres(): void
    {
        $attendus = [21 => 'vingt et un', 71 => 'soixante et onze', 80 => 'quatre-vingts', 81 => 'quatre-vingt-un', 99 => 'quatre-vingt-dix-neuf',
            200 => 'deux cents', 280 => 'deux cent quatre-vingts', 1000 => 'mille', 80000 => 'quatre-vingt mille', 201000 => 'deux cent un mille',
            2500000 => 'deux millions cinq cent mille', 1234567 => 'un million deux cent trente-quatre mille cinq cent soixante-sept'];
        foreach ($attendus as $n => $lettres) {
            $this->assertSame($lettres, Lettres::nombre($n));
        }
        $this->assertSame('un million de francs CFA', Lettres::montant(1000000));
        $this->assertSame('mille deux cent cinquante euros et cinquante centimes', Lettres::montant(1250.5, 'EUR'));
    }

    public function test_format_a_la_francaise(): void
    {
        $this->assertSame("1\u{00A0}250,5", Format::quantite(1250.5));
        $this->assertSame('+3', Format::quantite(3, true));
        $this->assertSame('-0,25', Format::quantite(-0.25, true));
        $this->assertSame('100', Format::quantite(100));
        $this->assertSame("2\u{00A0}531\u{00A0}250", Format::montant(2531250.4));
        $this->assertSame("12\u{00A0}500,00", Format::montant(12500, 'EUR'));
        $this->assertSame('31/12/2027', Format::date('2027-12-31'));
    }

    public function test_pdf_valide_et_tableau_sur_plusieurs_pages(): void
    {
        $f = new Feuille(['societe' => 'Congo Telecom', 'pied' => 'Essai'], "Bon d'entrée", 'BE-ESS-26-00001', 'P', 'DUPLICATA',
            '08/12/2026 à 10:00', 'Agent d\'essai');
        $f->infos(['Site' => 'ESS — Site d\'essai', 'Fournisseur' => 'Huawei (Congo)']);
        $lignes = array_map(fn ($i) => [(string) $i, "REF-{$i}", ['Câble fibre optique 12 brins', 'Lot L-'.$i], '1 000'], range(1, 80));
        $f->tableau([['titre' => 'N°', 'largeur' => 10], ['titre' => 'Référence', 'largeur' => 30], ['titre' => 'Désignation'],
            ['titre' => 'Quantité', 'largeur' => 20, 'align' => 'D']], $lignes, ['Total', [3 => '80 000']]);
        $f->signatures(['Magasinier', 'Livreur']);
        $pdf = $f->rendu();

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        preg_match('/\/Count (\d+)/', $pdf, $m);
        $this->assertGreaterThan(1, (int) $m[1]);
        // La table des positions (xref) pointe exactement sur chaque objet : le fichier s'ouvre partout
        preg_match('/startxref\n(\d+)/', $pdf, $x);
        $this->assertSame('xref', substr($pdf, (int) $x[1], 4));
        preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $positions);
        foreach ($positions[1] as $k => $position) {
            $this->assertStringStartsWith(($k + 1).' 0 obj', substr($pdf, (int) $position, 12));
        }
        // Parenthèses échappées, accents en Windows-1252, filigrane et numérotation des pages
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $flux);
        $texte = mb_convert_encoding(implode('', array_map(fn ($s) => @gzuncompress($s) ?: $s, $flux[1])), 'UTF-8', 'Windows-1252');
        $this->assertStringContainsString('(Huawei \(Congo\))', $texte);
        $this->assertStringContainsString('(Câble fibre optique 12 brins)', $texte);
        $this->assertStringContainsString('(DUPLICATA)', $texte);
        $this->assertStringContainsString("(Page {$m[1]} / {$m[1]})", $texte);
        $this->assertSame((int) $m[1], substr_count($texte, '(Référence)'));    // en-têtes de colonnes répétés sur chaque page
    }

    public function test_coupure_des_lignes(): void
    {
        $pdf = new Pdf();
        $lignes = $pdf->couper('ONT Huawei HG8245H fibre optique GPON avec Wi-Fi', 30, 9);
        $this->assertGreaterThan(1, count($lignes));
        foreach ($lignes as $ligne) {
            $this->assertLessThanOrEqual(30, $pdf->largeurTexte($ligne, 9));
        }
        $this->assertSame('ONT Huawei HG8245H fibre optique GPON avec Wi-Fi', implode(' ', $lignes));
        // Un numéro de série plus long que la colonne est coupé, rien n'est perdu
        $morceaux = $pdf->couper('SN-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', 20, 9);
        $this->assertSame('SN-ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', implode('', $morceaux));
        $this->assertSame("L'article…", $pdf->raccourcir("L'article est trop long", $pdf->largeurTexte("L'article…", 9), 9));
    }
}
