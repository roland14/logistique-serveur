<?php

namespace App\Modules\Achats;

use App\Commun\Permissions\Registre;

/**
 * Permissions du module Achats. Les bons de commande sont « par site » (le magasin de livraison) ;
 * le fichier des fournisseurs est commun à tous les sites. La réception utilise « stock.entree.saisir ».
 */
class Permissions
{
    public static function declarer(): void
    {
        Registre::declarer('Achats', [
            ['achats.consulter', 'Consulter les bons de commande et les reliquats fournisseurs'],
            ['achats.commandes.saisir', 'Saisir et modifier un bon de commande (avant validation)'],
            ['achats.commandes.valider', 'Valider un bon de commande'],
            ['achats.commandes.gerer', 'Clôturer le reliquat ou annuler un bon de commande'],
            ['achats.fournisseurs.gerer', 'Créer et modifier les fournisseurs', false],
            ['achats.da.saisir', "Saisir une demande d'achat"],
            ['achats.da.approuver', "Approuver ou rejeter une demande d'achat"],
            ['achats.consultations.gerer', 'Consulter des fournisseurs : demandes de devis, saisie des devis, attribution'],
            ['achats.retours.saisir', 'Renvoyer du matériel au fournisseur et suivre le règlement (avoir, remplacement…)'],
            ['achats.fournisseurs.evaluer', 'Évaluer les fournisseurs (qualité, délai, prix, service)', false],
            ['achats.prix.voir', "Voir les prix des achats (bons de commande, demandes d'achat, derniers prix) ; sans ce droit, les prix sont masqués", false],
        ]);
        Registre::proposer('MAGASINIER', 'achats.consulter', 'achats.da.saisir');
        Registre::proposer('CHEF_MAG', 'achats.consulter', 'achats.commandes.saisir', 'achats.da.saisir', 'achats.consultations.gerer',
            'achats.retours.saisir', 'achats.fournisseurs.evaluer');
        Registre::proposer('RESP_LOG', 'achats.consulter', 'achats.commandes.saisir', 'achats.commandes.valider',
            'achats.commandes.gerer', 'achats.fournisseurs.gerer', 'achats.da.saisir', 'achats.da.approuver', 'achats.consultations.gerer',
            'achats.retours.saisir', 'achats.fournisseurs.evaluer');
        Registre::proposer('AUDITEUR', 'achats.consulter');
    }
}
