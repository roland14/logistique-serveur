<?php

namespace App\Modules\Stock\Services;

use Illuminate\Support\Facades\DB;

/**
 * Déclarée dans config/modules.php (« utilisation_articles ») : un article qui a des mouvements de stock ne peut plus
 * changer d'unité ni de mode de suivi, ni être supprimé (le catalogue le vérifie).
 */
class UtilisationArticle
{
    public static function raison(string $articleId): ?string
    {
        return DB::table('stock.mouvements')->where('article_id', $articleId)->exists() ? 'il a des mouvements de stock' : null;
    }
}
