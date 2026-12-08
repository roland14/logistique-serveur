<?php

namespace App\Commun;

/** Outils de texte partagés par les modules. */
class Texte
{
    /** Supprime les espaces en trop ; une chaîne vide devient null. */
    public static function nettoyer(?string $texte): ?string
    {
        if ($texte === null) {
            return null;
        }
        $texte = trim(preg_replace('/\s+/u', ' ', $texte));

        return $texte === '' ? null : $texte;
    }

    /** Codes : majuscules, espaces remplacés par des tirets (« bzv mag » -> « BZV-MAG »). */
    public static function code(string $code): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '-', trim($code)));
    }

    /** « Câble  FIBRE » -> « cable fibre » : minuscules, sans accents, espaces simples (pour la recherche). */
    public static function pourRecherche(?string $texte): string
    {
        $t = mb_strtolower((string) $texte);
        // Sans dépendre de l'extension intl (pas toujours activée sous Windows)
        $t = strtr($t, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c',
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ý' => 'y', 'ÿ' => 'y', 'œ' => 'oe', 'æ' => 'ae',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $t));
    }
}
