<?php

namespace App\Modules\Catalogue;

use App\Commun\Permissions\Registre;

/** Permissions du module Catalogue. La consultation est ouverte à tout utilisateur connecté. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Catalogue', [
            ['catalogue.articles.gerer', 'Créer, modifier et désactiver les articles', false],
            ['catalogue.referentiels.gerer', 'Gérer les familles et les unités', false],
        ]);
        Registre::proposer('RESP_LOG', 'catalogue.articles.gerer', 'catalogue.referentiels.gerer');
        Registre::proposer('CHEF_MAG', 'catalogue.articles.gerer');
    }
}
