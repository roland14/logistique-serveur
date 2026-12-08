<?php

/*
| Documents imprimés (PDF) et étiquettes.
| L'en-tête et le pied de page se règlent dans le fichier .env, sans toucher au code :
|   DOCUMENTS_SOCIETE="Congo Telecom"
|   DOCUMENTS_SERVICE="Direction de la Logistique"
|   DOCUMENTS_ADRESSE="Brazzaville, République du Congo — Tél. …"
|   DOCUMENTS_PIED="Document de gestion interne"
*/
return [
    'entete' => [
        'societe' => env('DOCUMENTS_SOCIETE', 'Congo Telecom'),
        'service' => env('DOCUMENTS_SERVICE', 'Direction de la Logistique'),
        'adresse' => env('DOCUMENTS_ADRESSE', 'Brazzaville, République du Congo'),
        'pied' => env('DOCUMENTS_PIED', 'Document de gestion interne — toute rature ou surcharge le rend nul'),
    ],

    // Planche d'étiquettes autocollantes A4, en millimètres. Par défaut : 3 colonnes × 8 lignes de 70 × 37 mm
    // (planches courantes « 24 étiquettes »). Pour un autre modèle, reprendre les mesures indiquées sur la boîte.
    'etiquettes' => [
        'colonnes' => (int) env('ETIQUETTES_COLONNES', 3),
        'lignes' => (int) env('ETIQUETTES_LIGNES', 8),
        'largeur' => (float) env('ETIQUETTES_LARGEUR', 70),
        'hauteur' => (float) env('ETIQUETTES_HAUTEUR', 37),
        'marge_haut' => (float) env('ETIQUETTES_MARGE_HAUT', 0.5),
        'marge_gauche' => (float) env('ETIQUETTES_MARGE_GAUCHE', 0),
        'ecart_horizontal' => (float) env('ETIQUETTES_ECART_HORIZONTAL', 0),
        'ecart_vertical' => (float) env('ETIQUETTES_ECART_VERTICAL', 0),
        'maximum' => 1000,                   // étiquettes au plus par impression
    ],
];
