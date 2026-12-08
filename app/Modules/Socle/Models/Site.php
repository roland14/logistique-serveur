<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Magasin, entrepôt ou dépôt : BZV-MAG, BZV-ENT, PN, OYO, DOL, OUE, OUZ… */
class Site extends Modele
{
    protected $table = 'socle.sites';

    protected $casts = ['actif' => 'boolean'];
}
