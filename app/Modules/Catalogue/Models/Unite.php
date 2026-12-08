<?php

namespace App\Modules\Catalogue\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Unité de gestion : U, M, KG… ; « decimales » fixe la précision des quantités (0 = entiers seulement). */
class Unite extends Modele
{
    protected $table = 'catalogue.unites';

    protected $casts = ['decimales' => 'integer', 'actif' => 'boolean'];
}
