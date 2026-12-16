<?php

namespace App\Modules\Administration;

use App\Commun\Permissions\Registre;

/**
 * Droits d'administration hors rôles standard : personnalisation des documents imprimés, et suppressions définitives
 * (à attribuer à un compte précis, de préférence le temps du nettoyage des essais, puis à retirer).
 */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Administration', [
            ['admin.documents.personnaliser', 'Personnaliser les documents imprimés (logo, en-tête, pieds de page, couleur, code QR, signatures) et la page de connexion', false],
            ['admin.donnees.supprimer', 'Supprimer définitivement des bons validés et des articles (essais, erreurs d\'import) ; tout est gardé au journal d\'audit', false],
        ]);
    }
}
