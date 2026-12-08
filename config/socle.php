<?php

/*
| Réglages du module Socle (connexion et sécurité).
*/
return [
    // Durée du jeton d'accès (minutes) et du jeton de renouvellement (jours)
    'acces_minutes' => (int) env('SOCLE_ACCES_MINUTES', 30),
    'renouvellement_jours' => (int) env('SOCLE_RENOUVELLEMENT_JOURS', 7),

    // Verrouillage du compte après plusieurs mots de passe faux
    'echecs_avant_verrouillage' => (int) env('SOCLE_ECHECS_MAX', 5),
    'verrouillage_minutes' => (int) env('SOCLE_VERROUILLAGE_MINUTES', 15),

    // Mot de passe : longueur minimale (avec au moins une lettre et un chiffre)
    'longueur_min_mot_de_passe' => (int) env('SOCLE_LONGUEUR_MDP', 8),
];
