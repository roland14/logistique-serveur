<?php

/*
| Modules actifs.
| - permissions : chaque module déclare ses permissions dans une classe « Permissions » (méthode statique declarer()).
| - utilisation_articles : classes qui disent si un article est déjà utilisé (méthode statique raison(string $articleId)) ;
|   un article utilisé ne peut plus changer d'unité ni de mode de suivi, ni être supprimé.
*/
return [
    'permissions' => [
        App\Modules\Socle\Permissions::class,
        App\Modules\Catalogue\Permissions::class,
        App\Modules\Stock\Permissions::class,
        App\Modules\Demandes\Permissions::class,
        App\Modules\Achats\Permissions::class,
        App\Modules\Parc\Permissions::class,
        App\Modules\Transport\Permissions::class,
        App\Modules\Equipements\Permissions::class,
        App\Modules\Fichiers\Permissions::class,
        App\Modules\Analyses\Permissions::class,
        App\Modules\Administration\Permissions::class,
        App\Modules\Prets\Permissions::class,
    ],

    // Prévenus après chaque écriture dans le journal d'audit (méthode apresJournal(JournalAudit $entree)).
    'apres_journal' => [
        App\Modules\Notifications\Services\Regles::class,
        App\Modules\Equipements\Services\Garanties::class,           // garantie ouverte à la réception des appareils
    ],

    'utilisation_articles' => [
        App\Modules\Stock\Services\UtilisationArticle::class,
        App\Modules\Demandes\Services\UtilisationArticle::class,
        App\Modules\Achats\Services\UtilisationArticle::class,
    ],

    // Stock réservé (non stocké : calculé par ces classes, méthode statique quantite(siteId, articleId, ?exclure)).
    'reservations' => [
        App\Modules\Demandes\Services\Reservations::class,
    ],

    // Quantités en commande chez les fournisseurs (méthode statique enCommande(siteId, articleId)), pour les seuils.
    'approvisionnements' => [
        App\Modules\Achats\Services\Approvisionnement::class,
    ],

    // Objets auxquels on peut joindre des fichiers : table, colonne (ou expression SQL) du site, permission pour les voir.
    // 'site' => null : objet commun à tous les sites (il suffit d'avoir la permission sur un site).
    'pieces_jointes' => [
        'piece' => ['table' => 'stock.pieces', 'site' => 'site_id', 'permission' => 'stock.consulter'],
        'transfert' => ['table' => 'stock.transferts', 'site' => 'site_depart_id', 'permission' => 'stock.consulter'],
        'inventaire' => ['table' => 'stock.inventaires', 'site' => 'site_id', 'permission' => 'stock.consulter'],
        'demande' => ['table' => 'demandes.demandes', 'site' => 'site_id', 'permission' => 'demandes.consulter'],
        'commande' => ['table' => 'achats.commandes', 'site' => 'site_id', 'permission' => 'achats.consulter'],
        'demande_achat' => ['table' => 'achats.demandes_achat', 'site' => 'site_id', 'permission' => 'achats.consulter'],
        'consultation' => ['table' => 'achats.consultations', 'site' => 'site_id', 'permission' => 'achats.consulter'],
        'retour' => ['table' => 'achats.retours', 'site' => 'site_id', 'permission' => 'achats.consulter'],
        'fournisseur' => ['table' => 'achats.fournisseurs', 'site' => null, 'permission' => 'achats.consulter'],
        'vehicule' => ['table' => 'parc.vehicules', 'site' => 'site_id', 'permission' => 'parc.consulter'],
        'mission' => ['table' => 'parc.missions', 'site' => 'site_id', 'permission' => 'parc.consulter'],
        'sinistre' => ['table' => 'parc.sinistres', 'site' => 'site_id', 'permission' => 'parc.consulter'],
        'entretien' => ['table' => 'parc.entretiens', 'permission' => 'parc.consulter',
            'site' => '(select v.site_id from parc.vehicules v where v.id = vehicule_id)'],
        'expedition' => ['table' => 'transport.expeditions', 'site' => 'site_id', 'permission' => 'transport.consulter'],
        'contrat' => ['table' => 'equipements.contrats', 'site' => 'site_id', 'permission' => 'equipements.consulter'],
        'lieu' => ['table' => 'equipements.lieux', 'site' => 'site_id', 'permission' => 'equipements.consulter'],
        'pret' => ['table' => 'prets.prets', 'site' => 'site_id', 'permission' => 'prets.consulter'],
        'pose' => ['table' => 'equipements.poses', 'permission' => 'equipements.consulter',
            'site' => '(select l.site_id from equipements.lieux l where l.id = lieu_id)'],
    ],
];
