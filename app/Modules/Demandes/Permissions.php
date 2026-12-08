<?php

namespace App\Modules\Demandes;

use App\Commun\Permissions\Registre;

/**
 * Permissions du module Demandes, par site (le magasin qui sert la demande).
 * Pour le moment, les magasiniers saisissent les demandes pour le compte des directions ; quand les directions
 * saisiront elles-mêmes, il suffira de leur donner « demandes.saisir » et de le retirer aux magasiniers.
 */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Demandes', [
            ['demandes.consulter', 'Consulter les demandes de matériel'],
            ['demandes.saisir', 'Saisir une demande de matériel'],
            ['demandes.approuver', 'Approuver ou rejeter une demande'],
            ['demandes.gerer', 'Clôturer le reliquat ou annuler une demande'],
        ]);
        Registre::proposer('MAGASINIER', 'demandes.consulter', 'demandes.saisir');
        Registre::proposer('CHEF_MAG', 'demandes.consulter', 'demandes.saisir', 'demandes.approuver', 'demandes.gerer');
        Registre::proposer('RESP_LOG', 'demandes.consulter', 'demandes.approuver', 'demandes.gerer');
        Registre::proposer('AUDITEUR', 'demandes.consulter');
    }
}
