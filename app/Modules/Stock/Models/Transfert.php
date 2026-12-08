<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Transfert entre deux sites : expédié (stock en transit), puis réceptionné (avec ou sans écart) ou annulé. */
class Transfert extends Modele
{
    public const STATUTS = [
        'EN_TRANSIT' => 'En transit',
        'RECU' => 'Reçu',
        'RECU_AVEC_ECART' => 'Reçu avec écart',
        'ANNULE' => 'Annulé',
    ];

    protected $table = 'stock.transferts';

    protected $casts = ['date_expedition' => 'date', 'date_reception' => 'date'];

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneTransfert::class, 'transfert_id')->orderBy('ligne');
    }
}
