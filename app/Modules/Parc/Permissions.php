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
            ['parc.cartes.gerer', 'Gérer les cartes carburant et importer les relevés du pétrolier'],
            ['parc.sinistres.gerer', 'Déclarer et suivre les sinistres (accident, vol…)'],
            ['parc.pneus.gerer', 'Gérer les pneus : montage, démontage, réforme'],
            ['parc.reservations.demander', 'Demander un véhicule de pool'],
            ['parc.reservations.gerer', 'Confirmer ou refuser les réservations de véhicules'],
        ]);
        Registre::roleStandard('GEST_PARC', 'Gestionnaire du parc auto', 'Gère les véhicules, chauffeurs, missions, carburant et entretiens.');
        $tout = ['parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir', 'parc.entretiens.gerer', 'parc.cartes.gerer',
            'parc.sinistres.gerer', 'parc.pneus.gerer', 'parc.reservations.demander', 'parc.reservations.gerer'];
        Registre::proposer('GEST_PARC', ...$tout);
        Registre::proposer('RESP_LOG', ...$tout);
        Registre::proposer('CHEF_MAG', 'parc.consulter', 'parc.reservations.demander');
        Registre::proposer('MAGASINIER', 'parc.reservations.demander');
        Registre::proposer('AUDITEUR', 'parc.consulter');
    }
}
