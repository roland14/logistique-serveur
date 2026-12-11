<?php

/*
| Module d'analyse M10 : projet Python séparé (logistique-analyse).
| ANALYSE_DOSSIER : dossier de ce projet ; ANALYSE_PYTHON : son interpréteur (le Python de son .venv).
| ANALYSE_ACTIF=false : le planificateur ne le lance pas, par exemple tant que Python n'est pas installé.
*/
return [
    'actif' => (bool) env('ANALYSE_ACTIF', true),
    'dossier' => env('ANALYSE_DOSSIER', dirname(base_path()).DIRECTORY_SEPARATOR.'logistique-analyse'),
    'python' => env('ANALYSE_PYTHON', PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'),
    'heure' => env('ANALYSE_HEURE', '05:30'),          // avant les alertes de 06:30
    'delai_secondes' => 1800,
];
