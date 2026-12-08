<?php

namespace App\Modules\Demandes\Services;

use Illuminate\Support\Facades\DB;

/** Déclarée dans config/modules.php : un article demandé ne peut plus être supprimé du catalogue. */
class UtilisationArticle
{
    public static function raison(string $articleId): ?string
    {
        return DB::table('demandes.lignes')->where('article_id', $articleId)->exists() ? 'il figure dans des demandes' : null;
    }
}
