<?php

namespace App\Modules\Prets;

use App\Commun\Permissions\Registre;

/** Permissions du module Prêts : outillage et matériel prêtés ou affectés aux agents, par site. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Prêts et affectations', [
            ['prets.consulter', 'Voir les prêts et affectations de matériel aux agents, et qui détient quoi'],
            ['prets.gerer', 'Prêter ou affecter du matériel à un agent, enregistrer son retour, annuler un prêt'],
        ]);
        Registre::proposer('MAGASINIER', 'prets.consulter', 'prets.gerer');
        Registre::proposer('CHEF_MAG', 'prets.consulter', 'prets.gerer');
        Registre::proposer('RESP_LOG', 'prets.consulter', 'prets.gerer');
        Registre::proposer('TECHNICIEN', 'prets.consulter');
        Registre::proposer('AUDITEUR', 'prets.consulter');
    }
}
