<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Réservations : le stock promis aux demandes approuvées et pas encore servies.
 * Les quantités viennent des modules déclarés dans config/modules.php (« reservations ») : rien n'est recopié,
 * une demande servie, clôturée ou annulée libère aussitôt sa réservation.
 *
 * Une sortie ordinaire (ou un transfert) ne peut pas prendre du stock réservé, sauf avec le droit
 * « stock.reservations.ignorer » et en le demandant explicitement.
 */
class Reservations
{
    /** Millièmes réservés pour cet article sur ce site (hors la demande $exclure, qui se sert elle-même). */
    public static function quantite(string $siteId, string $articleId, ?string $exclure = null): int
    {
        $total = 0;
        foreach (config('modules.reservations', []) as $classe) {
            $total += $classe::quantite($siteId, $articleId, $exclure);
        }

        return $total;
    }

    /** Stock utilisable (hors quarantaine) d'un article sur un site, en millièmes. */
    public static function utilisable(string $siteId, string $articleId): int
    {
        return Quantites::milliemes(DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->where('s.site_id', $siteId)->where('s.article_id', $articleId)->where('e.type_emplacement', '<>', 'QUARANTAINE')
            ->sum('s.quantite') ?? 0);
    }

    /** @param  array<int, array>  $lignes  lignes préparées (Mouvements::preparer) */
    public static function controlerLignes(Connecte $c, Site $site, array $lignes, ?string $demandeId, bool $ignorer): void
    {
        if ($ignorer) {
            $c->droits()->exigerSite('stock.reservations.ignorer', $site->id);

            return;
        }
        $parArticle = [];
        foreach ($lignes as $l) {
            $parArticle[$l['article']->id] = [$l['article'], ($parArticle[$l['article']->id][1] ?? 0) + $l['q']];
        }
        foreach ($parArticle as [$article, $q]) {
            self::controler($site, $article, $q, $demandeId);
        }
    }

    public static function controler(Site $site, Article $a, int $q, ?string $demandeId = null): void
    {
        $reserve = self::quantite($site->id, $a->id, $demandeId);
        if ($reserve === 0) {
            return;
        }
        $libre = self::utilisable($site->id, $a->id) - $reserve;
        if ($q > $libre) {
            throw ErreurMetier::regle('STOCK_RESERVE', "{$a->reference} : ".Quantites::texte($reserve).' réservé(s) pour des demandes '
                .'approuvées ; '.Quantites::texte(max(0, $libre)).' seulement est libre ('.Quantites::texte($q).' demandé). Servez la '
                .'demande concernée, ou demandez à un responsable de passer outre.',
                ['reserve' => $reserve / 1000, 'libre' => max(0, $libre) / 1000, 'demande' => $q / 1000]);
        }
    }
}
