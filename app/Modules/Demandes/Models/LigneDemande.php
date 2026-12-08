<?php

namespace App\Modules\Demandes\Models;

use App\Commun\BaseDeDonnees\Modele;

class LigneDemande extends Modele
{
    public $timestamps = false;

    protected $table = 'demandes.lignes';

    protected $casts = ['ligne' => 'integer'];
}
