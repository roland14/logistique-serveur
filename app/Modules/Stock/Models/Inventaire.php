<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Inventaire d'une zone : photo du stock, comptage à l'aveugle, validation par une autre personne. */
class Inventaire extends Modele
{
    public const TYPES = ['COMPLET' => 'Complet', 'PARTIEL' => 'Partiel', 'TOURNANT' => 'Comptage tournant'];

    public const STATUTS = ['EN_COURS' => 'En cours', 'VALIDE' => 'Validé', 'ANNULE' => 'Annulé'];

    protected $table = 'stock.inventaires';

    protected $casts = [
        'date_inventaire' => 'date',
        'emplacement_ids' => 'array',
        'article_ids' => 'array',
        'valide_le' => 'datetime',
    ];
}
