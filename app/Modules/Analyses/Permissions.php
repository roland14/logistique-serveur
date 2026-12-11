<?php

namespace App\Modules\Analyses;

use App\Commun\Permissions\Registre;

/** Permissions du module d'analyse : consulter les analyses d'un site (prévisions, ABC, couverture, coûts du parc). */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Analyses', [
            ['analyses.consulter', 'Consulter les analyses : prévisions, classes ABC, couverture, stock dormant, seuils recommandés, coûts du parc'],
        ]);
        Registre::proposer('CHEF_MAG', 'analyses.consulter');
        Registre::proposer('RESP_LOG', 'analyses.consulter');
        Registre::proposer('GEST_PARC', 'analyses.consulter');
        Registre::proposer('AUDITEUR', 'analyses.consulter');
    }
}
