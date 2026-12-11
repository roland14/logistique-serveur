<?php

namespace App\Modules\Catalogue\Models;

use App\Commun\BaseDeDonnees\Modele;
use App\Modules\Achats\Models\Fournisseur;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Article extends Modele
{
    public const TYPES = ['CONSOMMABLE', 'EQUIPEMENT', 'OUTILLAGE', 'PIECE_VEHICULE'];

    public const SUIVIS = ['AUCUN', 'SERIE', 'LOT'];

    protected $table = 'catalogue.articles';

    protected $hidden = ['texte_recherche'];

    protected $casts = ['perissable' => 'boolean', 'actif' => 'boolean'];

    public function famille(): BelongsTo
    {
        return $this->belongsTo(Famille::class, 'famille_id');
    }

    /** Fournisseur habituel de l'article. */
    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class);
    }

    public function unite(): BelongsTo
    {
        return $this->belongsTo(Unite::class, 'unite_id');
    }

    public function codes(): HasMany
    {
        return $this->hasMany(CodeArticle::class, 'article_id')->orderBy('code');
    }
}
