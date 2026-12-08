<?php

namespace App\Modules\Parc\Models;

use App\Commun\BaseDeDonnees\Modele;

class Mission extends Modele
{
    protected $table = 'parc.missions';

    protected $casts = ['depart_le' => 'datetime', 'retour_le' => 'datetime', 'km_depart' => 'integer', 'km_retour' => 'integer'];
}
