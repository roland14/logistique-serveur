<?php

namespace App\Modules\Stock;

use App\Commun\Permissions\Registre;

/** Permissions du module Stock : toutes « par site », elles s'appliquent au périmètre de sites de l'utilisateur. */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Stock', [
            ['stock.consulter', 'Consulter le stock, les bons, les transferts et les fiches de stock'],
            ['stock.entree.saisir', 'Saisir les entrées (réceptions, retours, stock initial)'],
            ['stock.sortie.saisir', 'Saisir les sorties'],
            ['stock.ajustement.saisir', 'Saisir les ajustements (casse, perte, vol, écart constaté…)'],
            ['stock.deplacement.saisir', "Déplacer du matériel d'un emplacement à un autre, mettre en quarantaine"],
            ['stock.quarantaine.liberer', 'Libérer du matériel en quarantaine'],
            ['stock.transfert.expedier', 'Expédier un transfert vers un autre site'],
            ['stock.transfert.recevoir', 'Réceptionner un transfert venant d\'un autre site'],
            ['stock.annuler', 'Annuler un bon ou un transfert (contre-passation)'],
            ['stock.emplacements.gerer', "Créer et modifier les emplacements d'un site"],
            ['stock.audit', 'Consulter le contrôle de cohérence du stock (audit)'],
            ['stock.inventaire.gerer', 'Ouvrir et annuler un inventaire'],
            ['stock.inventaire.compter', 'Saisir les comptages d\'inventaire (à l\'aveugle)'],
            ['stock.inventaire.valider', 'Valider un inventaire et passer ses écarts en stock'],
            ['stock.cloture', 'Clôturer une période (plus aucun mouvement avant la date clôturée)', false],
            ['stock.seuils.gerer', 'Définir les seuils de réapprovisionnement (minimum, maximum)'],
            ['stock.reservations.ignorer', 'Sortir du stock réservé pour des demandes approuvées (passer outre)'],
        ]);
        Registre::proposer('MAGASINIER', 'stock.consulter', 'stock.entree.saisir', 'stock.sortie.saisir', 'stock.deplacement.saisir',
            'stock.transfert.expedier', 'stock.transfert.recevoir', 'stock.inventaire.compter');
        Registre::proposer('CHEF_MAG', 'stock.consulter', 'stock.entree.saisir', 'stock.sortie.saisir', 'stock.ajustement.saisir',
            'stock.deplacement.saisir', 'stock.quarantaine.liberer', 'stock.transfert.expedier', 'stock.transfert.recevoir',
            'stock.annuler', 'stock.emplacements.gerer', 'stock.inventaire.gerer', 'stock.inventaire.compter',
            'stock.inventaire.valider', 'stock.seuils.gerer');
        Registre::proposer('RESP_LOG', 'stock.consulter', 'stock.ajustement.saisir', 'stock.quarantaine.liberer', 'stock.annuler',
            'stock.emplacements.gerer', 'stock.audit', 'stock.inventaire.gerer', 'stock.inventaire.valider', 'stock.cloture',
            'stock.seuils.gerer', 'stock.reservations.ignorer');
        Registre::proposer('AUDITEUR', 'stock.consulter', 'stock.audit');
    }
}
