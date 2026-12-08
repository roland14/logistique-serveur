<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Direction ou service demandeur (Transmission, Commerciale, Maintenance…). */
class Direction extends Modele
{
    protected $table = 'socle.directions';

    protected $casts = ['actif' => 'boolean'];
}
