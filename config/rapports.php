<?php

/** Reporting du stock (synthèse nationale, rapports de consommation). Voir App\Modules\Rapports\Services\Rapports. */
return [
    // Moyenne de consommation : sorties des N derniers mois ÷ N
    'mois_consommation' => (int) env('RAPPORTS_MOIS_CONSOMMATION', 6),
    // Délai d'approvisionnement par défaut (jours), quand le fournisseur n'en indique pas
    'delai_appro' => (int) env('RAPPORTS_DELAI_APPRO', 90),
    // Délai de sécurité (jours)
    'delai_securite' => (int) env('RAPPORTS_DELAI_SECURITE', 45),
];
