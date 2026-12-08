<?php

namespace App\Modules\Parc;

use App\Commun\Permissions\Registre;

/** Permissions du module Parc auto, par site (le site d'affectation du véhicule). */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Parc auto', [
            ['parc.consulter', 'Consulter les véhicules, missions, pleins, entretiens et alertes du parc'],
            ['parc.vehicules.gerer', 'Gérer les véhicules, les chauffeurs et les documents (assurance, visite…)'],
            ['parc.missions.saisir', 'Ouvrir et clôturer les missions, saisir les pleins de carburant'],
            ['parc.entretiens.gerer', 'Ouvrir et terminer les entretiens et réparations'],
        ]);
        Registre::roleStandard('GEST_PARC', 'Gestionnaire du parc auto', 'Gère les véhicules, chauffeurs, missions, carburant et entretiens.');
        Registre::proposer('GEST_PARC', 'parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir', 'parc.entretiens.gerer');
        Registre::proposer('RESP_LOG', 'parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir', 'parc.entretiens.gerer');
        Registre::proposer('CHEF_MAG', 'parc.consulter');
        Registre::proposer('AUDITEUR', 'parc.consulter');
    }
}
