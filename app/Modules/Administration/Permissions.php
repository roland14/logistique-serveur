<?php

namespace App\Modules\Administration;

use App\Commun\Permissions\Registre;

/**
 * Suppressions définitives réservées à l'administrateur (aucun rôle standard ne les reçoit) : à attribuer à un compte
 * précis, de préférence le temps du nettoyage des essais, puis à retirer.
 */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Administration', [
            ['admin.donnees.supprimer', 'Supprimer définitivement des bons validés et des articles (essais, erreurs d\'import) ; tout est gardé au journal d\'audit', false],
        ]);
    }
}
