<?php

namespace App\Modules\Catalogue\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Famille d'articles, avec un niveau de sous-famille (parent_id). */
class Famille extends Modele
{
    protected $table = 'catalogue.familles';

    protected $casts = ['actif' => 'boolean'];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }
}
