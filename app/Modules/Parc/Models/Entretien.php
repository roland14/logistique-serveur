<?php

namespace App\Modules\Parc\Models;

use App\Commun\BaseDeDonnees\Modele;

class Entretien extends Modele
{
    protected $table = 'parc.entretiens';

    protected $casts = ['date_debut' => 'date', 'date_fin' => 'date', 'kilometrage' => 'integer', 'prochain_km' => 'integer', 'prochaine_date' => 'date'];
}
