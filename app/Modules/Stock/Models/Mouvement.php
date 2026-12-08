<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Ligne de bon : +quantité (sens 1) ou -quantité (sens -1) sur un emplacement. Jamais modifié ni effacé. */
class Mouvement extends Modele
{
    public const UPDATED_AT = null;

    protected $table = 'stock.mouvements';

    protected $casts = ['sens' => 'integer', 'ligne' => 'integer', 'date_mouvement' => 'date'];
}
