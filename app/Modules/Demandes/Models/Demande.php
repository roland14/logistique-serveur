<?php

namespace App\Modules\Demandes\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Demande de matériel d'une direction au magasin. */
class Demande extends Modele
{
    public const STATUTS = [
        'SOUMISE' => 'En attente d\'approbation',
        'APPROUVEE' => 'Approuvée',
        'REJETEE' => 'Rejetée',
        'CLOTUREE' => 'Clôturée',
        'ANNULEE' => 'Annulée',
    ];

    public const AVANCEMENTS = ['NON_SERVIE' => 'Non servie', 'PARTIELLE' => 'Servie en partie', 'SERVIE' => 'Servie'];

    protected $table = 'demandes.demandes';

    protected $casts = ['date_demande' => 'date', 'date_souhaitee' => 'date', 'traitee_le' => 'datetime'];
}
