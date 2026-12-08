<?php

namespace App\Commun\BaseDeDonnees;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Modèle de base : identifiant UUID, dates « cree_le » et « modifie_le ».
 * Chaque modèle indique sa table avec son schéma : protected $table = 'socle.sites';
 */
abstract class Modele extends Model
{
    use HasUuids;

    public const CREATED_AT = 'cree_le';

    public const UPDATED_AT = 'modifie_le';

    protected $guarded = [];
}
