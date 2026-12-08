<?php

namespace App\Modules\Achats\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Bon de commande à un fournisseur. */
class Commande extends Modele
{
    public const STATUTS = [
        'SAISIE' => 'En attente de validation',
        'VALIDEE' => 'Validée',
        'CLOTUREE' => 'Clôturée',
        'ANNULEE' => 'Annulée',
    ];

    public const AVANCEMENTS = ['NON_RECUE' => 'Non reçue', 'PARTIELLE' => 'Reçue en partie', 'RECUE' => 'Reçue'];

    protected $table = 'achats.commandes';

    protected $casts = ['date_commande' => 'date', 'date_livraison_prevue' => 'date', 'validee_le' => 'datetime'];
}
