<?php

namespace App\Modules\Achats\Models;

use App\Commun\BaseDeDonnees\Modele;

class LigneCommande extends Modele
{
    public $timestamps = false;

    protected $table = 'achats.lignes';

    protected $casts = ['ligne' => 'integer'];
}
