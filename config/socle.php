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

    // Mémoire courte des sessions et des droits (évite de relire la base distante à chaque requête).
    // Oubliée dès qu'on modifie comptes, rôles, affectations ou sessions ; sinon expire après ce délai.
    // Jours après l'approbation d'une demande d'achat sans bon de commande avant de relancer (alertes quotidiennes)
    'relance_da_jours' => (int) env('SOCLE_RELANCE_DA_JOURS', 5),

    // Sécurité : demandes par minute et par adresse IP (connexion, puis toute l'API) ; en-tête Server-Timing (détail des temps)
    'limite_connexion_minute' => (int) env('SOCLE_LIMITE_CONNEXION', 10),
    'limite_api_minute' => (int) env('SOCLE_LIMITE_API', 600),
    'server_timing' => env('SOCLE_SERVER_TIMING') === null ? null : (bool) env('SOCLE_SERVER_TIMING'),

    // Pièces jointes : disque Laravel (« local », ou « s3 » pour Supabase Storage / un stockage objet)
    'disque_fichiers' => env('FICHIERS_DISQUE', 'local'),
    // Tâches planifiées déclenchées par appel HTTP (Vercel Cron) : secret attendu dans « Authorization: Bearer … »
    'secret_taches' => env('CRON_SECRET'),

    'memoire_droits' => (bool) env('SOCLE_MEMOIRE', true),
    'memoire_magasin' => env('SOCLE_MEMOIRE_MAGASIN', 'file'),
    'memoire_secondes' => (int) env('SOCLE_MEMOIRE_SECONDES', 60),

    // Mesure des requêtes : en-tête Server-Timing (onglet Réseau du navigateur) et journal des requêtes lentes
    'requete_lente_ms' => (int) env('SOCLE_REQUETE_LENTE_MS', 1500),
];
