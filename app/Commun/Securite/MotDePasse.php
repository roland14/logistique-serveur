<?php

namespace App\Commun\Securite;

use App\Commun\Erreurs\ErreurMetier;

/** Règles des mots de passe. */
class MotDePasse
{
    /** Au moins N caractères, dont au moins une lettre et un chiffre. */
    public static function controlerRobustesse(string $motDePasse): void
    {
        $n = config('socle.longueur_min_mot_de_passe', 8);
        if (mb_strlen($motDePasse) < $n || ! preg_match('/\pL/u', $motDePasse) || ! preg_match('/\d/', $motDePasse)) {
            throw ErreurMetier::regle('MOT_DE_PASSE_FAIBLE',
                "Le mot de passe doit contenir au moins {$n} caractères, dont au moins une lettre et un chiffre.");
        }
    }

    /** 12 caractères faciles à lire et à dicter (sans 0/O ni 1/l/I), avec lettres et chiffres. */
    public static function provisoire(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        do {
            $m = '';
            for ($i = 0; $i < 12; $i++) {
                $m .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
        } while (! preg_match('/[A-Za-z]/', $m) || ! preg_match('/\d/', $m));

        return $m;
    }
}
