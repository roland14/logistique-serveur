<?php

namespace App\Modules\Achats\Services;

use Illuminate\Support\Facades\DB;

/** Déclarée dans config/modules.php : un article commandé ne peut plus être supprimé du catalogue. */
class UtilisationArticle
{
    public static function raison(string $articleId): ?string
    {
        return DB::table('achats.lignes')->where('article_id', $articleId)->exists() ? 'il figure dans des bons de commande' : null;
    }
}
