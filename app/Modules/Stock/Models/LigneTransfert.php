<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;

/** Ligne de transfert : un article, la quantité expédiée, puis la quantité reçue (et le motif de l'écart). */
class LigneTransfert extends Modele
{
    public const CREATED_AT = null;

    public const UPDATED_AT = null;

    public $timestamps = false;

    protected $table = 'stock.transfert_lignes';

    protected $casts = ['ligne' => 'integer'];
}
