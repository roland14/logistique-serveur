<?php

namespace App\Modules\Parc\Models;

use App\Commun\BaseDeDonnees\Modele;

class Document extends Modele
{
    protected $table = 'parc.documents';

    protected $casts = ['date_debut' => 'date', 'date_expiration' => 'date'];
}
