<?php

namespace App\Modules\Catalogue\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Autre code qui désigne le même article : ancienne référence (fichier Excel), code fournisseur, code-barres. */
class CodeArticle extends Modele
{
    public const ORIGINES = ['ANCIEN', 'FOURNISSEUR', 'CODE_BARRES', 'AUTRE'];

    protected $table = 'catalogue.codes_articles';

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'article_id');
    }
}
