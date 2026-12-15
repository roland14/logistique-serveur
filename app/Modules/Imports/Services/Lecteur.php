<?php

namespace App\Modules\Imports\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;

/**
 * Lecture d'un fichier tableur : Excel (.xlsx) ou CSV (séparateur « ; », « , » ou tabulation ; UTF-8 ou Windows).
 * La première ligne non vide donne les en-têtes, mis sous une forme simple : « Désignation » -> « designation »,
 * « Code unité » -> « code_unite ». Renvoie les lignes non vides, avec leur numéro dans le fichier (pour les messages).
 * Lecture sans bibliothèque externe : l'extension PHP « zip » suffit pour les fichiers Excel.
 */
class Lecteur
{
    public const MAX_LIGNES = 5000;

    /** Historique Excel : import groupé (requêtes par paquets), un journal d'une année tient dans un fichier. */
    public const MAX_LIGNES_HISTORIQUE = 60000;

    /** @return array{0: array<int, string>, 1: array<int, array<string, string>>} [en-têtes, [numéro de ligne => [en-tête => valeur]]] */
    public static function lire(string $chemin, string $nomOriginal, int $maxLignes = self::MAX_LIGNES): array
    {
        $extension = strtolower(pathinfo($nomOriginal, PATHINFO_EXTENSION));
        $brutes = match ($extension) {
            'xlsx' => self::lireXlsx($chemin),
            'csv', 'txt' => self::lireCsv($chemin),
            default => throw ErreurMetier::regle('FORMAT_NON_PRIS_EN_CHARGE', 'Envoyez un fichier Excel (.xlsx) ou CSV (.csv).'),
        };
        $entetes = null;
        $lignes = [];
        foreach ($brutes as $numero => $cellules) {
            $cellules = array_map(fn ($v) => trim((string) $v), $cellules);
            if (implode('', $cellules) === '') {
                continue;
            }
            if ($entetes === null) {
                $entetes = array_map([self::class, 'entete'], $cellules);
                continue;
            }
            $ligne = [];
            foreach ($entetes as $i => $entete) {
                if ($entete !== '') {
                    $ligne[$entete] = $cellules[$i] ?? '';
                }
            }
            $lignes[$numero] = $ligne;
            if (count($lignes) > $maxLignes) {
                throw ErreurMetier::regle('FICHIER_TROP_GRAND', 'Au plus '.$maxLignes.' lignes par fichier : découpez-le.');
            }
        }
        if ($entetes === null) {
            throw ErreurMetier::regle('FICHIER_VIDE', 'Le fichier est vide.');
        }

        return [$entetes, $lignes];
    }

    /** « Code unité (*) » -> « code_unite » */
    public static function entete(string $texte): string
    {
        $t = Texte::pourRecherche(preg_replace('/\(.*?\)|\*/u', '', $texte));

        return trim(preg_replace('/[^a-z0-9]+/', '_', $t), '_');
    }

    /** @return array<int, array<int, string>> [numéro de ligne (à partir de 1) => cellules] */
    private static function lireCsv(string $chemin): array
    {
        $contenu = file_get_contents($chemin);
        $contenu = preg_replace('/^\xEF\xBB\xBF/', '', $contenu);
        if (! mb_check_encoding($contenu, 'UTF-8')) {
            $contenu = mb_convert_encoding($contenu, 'UTF-8', 'Windows-1252');       // fichier enregistré par un Excel « à l'ancienne »
        }
        $premiere = strtok($contenu, "\n");
        $comptes = [';' => substr_count($premiere, ';'), ',' => substr_count($premiere, ','), "\t" => substr_count($premiere, "\t")];
        arsort($comptes);
        $separateur = (string) array_key_first($comptes);
        $flux = fopen('php://temp', 'r+');
        fwrite($flux, $contenu);
        rewind($flux);
        $lignes = [];
        $n = 0;
        while (($cellules = fgetcsv($flux, 0, $separateur, '"', '')) !== false) {
            $lignes[++$n] = $cellules;
        }
        fclose($flux);

        return $lignes;
    }

    /** @return array<int, array<int, string>> */
    private static function lireXlsx(string $chemin): array
    {
        if (! class_exists(\ZipArchive::class)) {
            throw ErreurMetier::regle('EXCEL_INDISPONIBLE', 'Le serveur ne sait pas lire les fichiers Excel (extension PHP « zip » absente) : '
                .'enregistrez le fichier au format CSV.');
        }
        $zip = new \ZipArchive();
        if ($zip->open($chemin) !== true) {
            throw ErreurMetier::regle('FICHIER_ILLISIBLE', 'Ce fichier Excel est illisible ou abîmé.');
        }
        try {
            $partages = [];
            if (($xml = $zip->getFromName('xl/sharedStrings.xml')) !== false) {
                foreach (self::xml($xml)->si as $si) {
                    $partages[] = self::texteRiche($si);
                }
            }
            $feuille = self::cheminPremiereFeuille($zip);
            $xml = $zip->getFromName($feuille);
            if ($xml === false) {
                throw ErreurMetier::regle('FICHIER_ILLISIBLE', 'Ce fichier Excel ne contient pas de feuille lisible.');
            }
            $lignes = [];
            foreach (self::xml($xml)->sheetData->row as $row) {
                $numero = (int) $row['r'];
                $cellules = [];
                foreach ($row->c as $c) {
                    $colonne = self::indexColonne(preg_replace('/\d+/', '', (string) $c['r']));
                    $type = (string) $c['t'];
                    $valeur = match ($type) {
                        's' => $partages[(int) $c->v] ?? '',
                        'inlineStr' => self::texteRiche($c->is),
                        'b' => ((string) $c->v) === '1' ? 'oui' : 'non',
                        default => (string) $c->v,
                    };
                    $cellules[$colonne] = $valeur;
                }
                if ($cellules !== []) {
                    $max = max(array_keys($cellules));
                    $lignes[$numero] = array_replace(array_fill(0, $max + 1, ''), $cellules);
                }
            }

            return $lignes;
        } finally {
            $zip->close();
        }
    }

    private static function cheminPremiereFeuille(\ZipArchive $zip): string
    {
        $classeur = self::xml($zip->getFromName('xl/workbook.xml') ?: '<x/>');
        $relations = self::xml($zip->getFromName('xl/_rels/workbook.xml.rels') ?: '<x/>');
        $sheets = $classeur->sheets->sheet ?? null;
        if ($sheets === null || count($sheets) === 0) {
            return 'xl/worksheets/sheet1.xml';
        }
        $rid = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        foreach ($relations->Relationship as $r) {
            if ((string) $r['Id'] === $rid) {
                $cible = ltrim((string) $r['Target'], '/');

                return str_starts_with($cible, 'xl/') ? $cible : 'xl/'.$cible;
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    private static function xml(string $contenu): \SimpleXMLElement
    {
        $x = simplexml_load_string($contenu, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        if ($x === false) {
            throw ErreurMetier::regle('FICHIER_ILLISIBLE', 'Ce fichier Excel est illisible ou abîmé.');
        }

        return $x;
    }

    private static function texteRiche(?\SimpleXMLElement $element): string
    {
        if ($element === null) {
            return '';
        }
        if (isset($element->t)) {
            return (string) $element->t;
        }
        $texte = '';
        foreach ($element->r ?? [] as $r) {
            $texte .= (string) $r->t;
        }

        return $texte;
    }

    /** « A » -> 0, « Z » -> 25, « AA » -> 26 */
    private static function indexColonne(string $lettres): int
    {
        $n = 0;
        foreach (str_split(strtoupper($lettres)) as $l) {
            $n = $n * 26 + (ord($l) - 64);
        }

        return $n - 1;
    }

    // ------------------------------------------------------------------ conversions des valeurs saisies
    /** « 1 234,5 » ou « 1234.5 » -> « 1234.5 » ; vide -> null */
    public static function nombre(?string $v): ?string
    {
        $v = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim((string) $v));
        if ($v === '') {
            return null;
        }
        $v = str_replace(',', '.', $v);

        return is_numeric($v) ? $v : throw new \InvalidArgumentException("« {$v} » n'est pas un nombre.");
    }

    /** « 31/12/2027 », « 2027-12-31 » ou le numéro de jour d'Excel -> « 2027-12-31 » ; vide -> null */
    public static function date(?string $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
            return $v;
        }
        if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $v, $m) && checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        }
        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {           // date Excel (jours depuis le 30/12/1899)
            return date('Y-m-d', (int) round(((float) $v - 25569) * 86400));
        }
        throw new \InvalidArgumentException("« {$v} » n'est pas une date (attendu : JJ/MM/AAAA).");
    }

    /** « oui », « x », « 1 », « vrai » -> true */
    public static function booleen(?string $v): bool
    {
        return in_array(Texte::pourRecherche((string) $v), ['oui', 'o', 'x', '1', 'vrai', 'yes', 'y', 'true'], true);
    }
}
