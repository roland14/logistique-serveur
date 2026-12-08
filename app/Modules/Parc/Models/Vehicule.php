<?php

namespace App\Modules\Parc\Models;

use App\Commun\BaseDeDonnees\Modele;

class Vehicule extends Modele
{
    protected $table = 'parc.vehicules';

    protected $casts = ['kilometrage' => 'integer', 'annee' => 'integer', 'date_mise_service' => 'date'];
}
