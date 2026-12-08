<?php

namespace App\Modules\Parc\Models;

use App\Commun\BaseDeDonnees\Modele;

class Chauffeur extends Modele
{
    protected $table = 'parc.chauffeurs';

    protected $casts = ['actif' => 'boolean', 'date_expiration_permis' => 'date'];
}
