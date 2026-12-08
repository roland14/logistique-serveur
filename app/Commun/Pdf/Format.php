<?php

namespace App\Commun\Pdf;

use App\Commun\Dates;
use Illuminate\Support\Carbon;

/** Écriture à la française pour les documents imprimés : 1 250,5 — 31/12/2027 — 08/12/2026 à 14:05. */
final class Format
{
    /** Quantité : jusqu'à 3 décimales, sans zéros inutiles. $signe : « + » devant les entrées. */
    public static function quantite(float|int|null $q, bool $signe = false): string
    {
        if ($q === null) {
            return '';
        }
        $texte = rtrim(rtrim(number_format(abs((float) $q), 3, ',', "\u{00A0}"), '0'), ',');
        $prefixe = $q < 0 ? '-' : ($signe && $q > 0 ? '+' : '');

        return $prefixe.$texte;
    }

    /** Montant : sans décimales en francs CFA, deux décimales dans les autres devises. */
    public static function montant(float|int|null $m, string $devise = 'XAF'): string
    {
        if ($m === null) {
            return '';
        }
        $decimales = in_array(strtoupper($devise), ['XAF', 'XOF'], true) ? 0 : 2;

        return number_format((float) $m, $decimales, ',', "\u{00A0}");
    }

    /** « 2026-12-31 » (ou date et heure ISO) → « 31/12/2026 ». */
    public static function date(?string $date): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        return strlen($date) <= 10 ? Carbon::parse($date)->format('d/m/Y') : Carbon::parse($date)->setTimezone(Dates::FUSEAU)->format('d/m/Y');
    }

    /** Horodatage → « 08/12/2026 à 14:05 », heure de Brazzaville. */
    public static function dateHeure(?string $horodatage = null): string
    {
        $moment = $horodatage === null ? Carbon::now(Dates::FUSEAU) : Carbon::parse($horodatage)->setTimezone(Dates::FUSEAU);

        return $moment->format('d/m/Y \à H:i');
    }
}
