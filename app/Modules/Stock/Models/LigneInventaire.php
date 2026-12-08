<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Ligne de comptage : un article (et un lot) à un emplacement, quantité théorique puis comptée. */
class LigneInventaire extends Modele
{
    public $timestamps = false;

    protected $table = 'stock.inventaire_lignes';

    protected $casts = ['series_comptees' => 'array', 'ajoutee_au_comptage' => 'boolean', 'compte_le' => 'datetime'];
}
