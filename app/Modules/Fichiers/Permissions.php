<?php

namespace App\Modules\Fichiers;

use App\Commun\Permissions\Registre;

/** Pièces jointes : les voir et en ajouter suit les droits de consultation de l'objet ; les retirer, c'est l'auteur ou ce droit. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Pièces jointes', [
            ['fichiers.retirer', 'Retirer une pièce jointe ajoutée par quelqu\'un d\'autre', false],
        ]);
        Registre::proposer('RESP_LOG', 'fichiers.retirer');
    }
}
