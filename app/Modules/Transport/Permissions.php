<?php

namespace App\Modules\Transport;

use App\Commun\Permissions\Registre;

/** Permissions du module Transport, par site de départ (le site de destination voit aussi ce qui lui arrive). */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Transport', [
            ['transport.consulter', 'Consulter les expéditions et les tournées'],
            ['transport.gerer', 'Préparer, faire partir, livrer ou annuler une expédition'],
        ]);
        Registre::proposer('MAGASINIER', 'transport.consulter', 'transport.gerer');
        Registre::proposer('CHEF_MAG', 'transport.consulter', 'transport.gerer');
        Registre::proposer('GEST_PARC', 'transport.consulter', 'transport.gerer');
        Registre::proposer('RESP_LOG', 'transport.consulter', 'transport.gerer');
        Registre::proposer('AUDITEUR', 'transport.consulter');
    }
}
