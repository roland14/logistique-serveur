<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;
use App\Modules\Socle\Models\Site;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Rayon, casier, zone d'un site : A-01-02, QUARANTAINE… Chaque site a au moins l'emplacement GENERAL. */
class Emplacement extends Modele
{
    public const GENERAL = 'GENERAL';

    public const TYPES = ['STOCKAGE', 'QUARANTAINE', 'RECEPTION', 'EXPEDITION'];

    protected $table = 'stock.emplacements';

    protected $casts = ['ordre_prelevement' => 'integer', 'actif' => 'boolean'];

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }
}
