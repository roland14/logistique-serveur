<?php

namespace App\Modules\Equipements;

use App\Commun\Permissions\Registre;

/** Permissions du module Équipements installés, par site logistique responsable du lieu. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Équipements installés', [
            ['equipements.consulter', 'Consulter le parc installé (lieux, appareils posés, historique)'],
            ['equipements.gerer', 'Poser, déposer et remplacer des équipements'],
            ['equipements.lieux.gerer', 'Créer et modifier les lieux d\'installation (sites techniques, clients…)'],
            ['equipements.garanties.gerer', 'Régler les durées de garantie et saisir ou annuler des garanties', false],
            ['equipements.contrats.gerer', 'Gérer les contrats (maintenance, location, support…) : création, renouvellement, résiliation'],
        ]);
        Registre::roleStandard('TECHNICIEN', 'Technicien d\'installation', 'Pose, dépose et remplace les équipements sur les sites et chez les clients.');
        Registre::proposer('TECHNICIEN', 'equipements.consulter', 'equipements.gerer');
        Registre::proposer('MAGASINIER', 'equipements.consulter');
        Registre::proposer('CHEF_MAG', 'equipements.consulter', 'equipements.gerer', 'equipements.lieux.gerer', 'equipements.garanties.gerer');
        Registre::proposer('RESP_LOG', 'equipements.consulter', 'equipements.gerer', 'equipements.lieux.gerer', 'equipements.garanties.gerer',
            'equipements.contrats.gerer');
        Registre::proposer('AUDITEUR', 'equipements.consulter');
    }
}
