<?php

namespace App\Modules\Socle;

use App\Commun\Permissions\Registre;

/** Permissions du module Socle (globales : elles ne dépendent d'aucun site) et rôles standards. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Administration', [
            ['admin.utilisateurs.gerer', 'Créer, modifier et désactiver les comptes utilisateurs', false],
            ['admin.roles.gerer', 'Créer les rôles et choisir leurs droits', false],
            ['admin.affectations.gerer', 'Attribuer les rôles et les sites aux utilisateurs', false],
            ['admin.journal.consulter', "Consulter le journal d'audit", false],
        ]);
        Registre::declarer('Référentiels', [
            ['referentiels.sites.gerer', 'Créer et modifier les sites (magasins, entrepôts)', false],
            ['referentiels.directions.gerer', 'Créer et modifier les directions', false],
        ]);

        // Rôles standards : les modules suivants y ajoutent leurs permissions avec Registre::proposer().
        Registre::roleStandard('RESP_LOG', 'Responsable logistique', 'Pilote la logistique sur les sites qui lui sont attribués.');
        Registre::roleStandard('CHEF_MAG', 'Chef magasin', "Responsable d'un ou plusieurs magasins : approuve, valide, contrôle.");
        Registre::roleStandard('MAGASINIER', 'Magasinier', 'Saisit les entrées, sorties et transferts de son magasin.');
        Registre::roleStandard('AUDITEUR', 'Auditeur', 'Consulte tout, ne modifie rien.');
        Registre::proposer('AUDITEUR', 'admin.journal.consulter');
    }
}
