<?php

namespace App\Modules\Achats\Models;

use App\Commun\BaseDeDonnees\Modele;

class Fournisseur extends Modele
{
    protected $table = 'achats.fournisseurs';

    protected $casts = ['actif' => 'boolean', 'delai_jours' => 'integer'];
}
