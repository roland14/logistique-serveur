<?php

namespace App\Modules\Catalogue\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Quantites;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Conditionnements d'un article (CARTON = 12 U, TOURET = 2 000 M…).
 *
 * Partout où l'on saisit des lignes (bons d'entrée et de sortie, transferts, bons de commande et leurs réceptions,
 * demandes d'achat, retours fournisseur), une ligne peut donner « conditionnement_id » et « nombre » au lieu de
 * « quantite » : la quantité en unité de base est calculée (nombre × contenu). Le stock reste en unité de base.
 *
 * Code-barres d'un conditionnement : celui imprimé sur le carton s'il est connu, sinon « RÉFÉRENCE*CODE »
 * (ex. ONT-HG8245H*CARTON), que l'application imprime sur ses propres étiquettes et sait relire.
 */
class Conditionnements
{
    public const SEPARATEUR = '*';

    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ gestion

    public function creer(Connecte $c, Article $a, array $d): string
    {
        $code = Texte::code($d['code']);
        if (str_contains($code, self::SEPARATEUR)) {
            throw ErreurMetier::regle('CODE_INVALIDE', 'Le caractère « * » est réservé aux codes-barres des étiquettes.');
        }
        if (DB::table('catalogue.conditionnements')->where('article_id', $a->id)->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("L'article {$a->reference} a déjà un conditionnement {$code}.", 'CONDITIONNEMENT_EXISTANT');
        }
        $decimales = (int) DB::table('catalogue.unites')->where('id', $a->unite_id)->value('decimales');
        $uniteCode = (string) DB::table('catalogue.unites')->where('id', $a->unite_id)->value('code');
        $quantite = Quantites::controler($d['quantite'], $decimales, $a->reference, $uniteCode);
        if ($quantite === 1000) {
            throw ErreurMetier::regle('CONDITIONNEMENT_INUTILE', 'Un conditionnement d\'une seule unité est l\'unité elle-même.');
        }
        $codeBarres = self::codeBarresLibre($d['code_barres'] ?? null);

        return DB::transaction(function () use ($c, $a, $d, $code, $quantite, $codeBarres) {
            if ($d['par_defaut'] ?? false) {
                DB::table('catalogue.conditionnements')->where('article_id', $a->id)->update(['par_defaut' => false, 'modifie_le' => now()]);
            }
            $id = (string) Str::uuid();
            DB::table('catalogue.conditionnements')->insert(['id' => $id, 'article_id' => $a->id, 'code' => $code,
                'libelle' => Texte::nettoyer($d['libelle'] ?? null), 'quantite' => Quantites::versBase($quantite),
                'code_barres' => $codeBarres, 'par_defaut' => (bool) ($d['par_defaut'] ?? false), 'actif' => true]);
            $this->journal->ecrire($c->id(), 'CONDITIONNEMENT', 'article', $a->id,
                apres: ['code' => $code, 'quantite' => $quantite / 1000, 'code_barres' => $codeBarres]);

            return $id;
        });
    }

    /** Libellé, code-barres, par défaut, actif. Le contenu ne change pas (créez un autre conditionnement). */
    public function modifier(Connecte $c, string $id, array $d): object
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $k = DB::table('catalogue.conditionnements')->where('id', $id)->lockForUpdate()->first()
                ?? throw ErreurMetier::introuvable('Conditionnement introuvable.');
            if (array_key_exists('quantite', $d) && Quantites::milliemes($d['quantite']) !== Quantites::milliemes($k->quantite)) {
                throw ErreurMetier::regle('CONTENU_FIGE', 'Le contenu d\'un conditionnement ne change pas : désactivez-le et créez-en un autre.');
            }
            $champs = ['modifie_le' => now()];
            if (array_key_exists('libelle', $d)) {
                $champs['libelle'] = Texte::nettoyer($d['libelle']);
            }
            if (array_key_exists('code_barres', $d)) {
                $champs['code_barres'] = self::codeBarresLibre($d['code_barres'], $k->id);
            }
            if (array_key_exists('actif', $d)) {
                $champs['actif'] = (bool) $d['actif'];
                if (! $d['actif']) {
                    $champs['par_defaut'] = false;
                }
            }
            if (($d['par_defaut'] ?? false) && ($champs['actif'] ?? $k->actif)) {
                DB::table('catalogue.conditionnements')->where('article_id', $k->article_id)->where('id', '<>', $k->id)
                    ->update(['par_defaut' => false, 'modifie_le' => now()]);
                $champs['par_defaut'] = true;
            } elseif (array_key_exists('par_defaut', $d) && ! $d['par_defaut']) {
                $champs['par_defaut'] = false;
            }
            DB::table('catalogue.conditionnements')->where('id', $k->id)->update($champs);
            $this->journal->ecrire($c->id(), 'MODIFICATION_CONDITIONNEMENT', 'article', $k->article_id,
                avant: (array) $k, apres: array_diff_key($champs, ['modifie_le' => 1]));

            return DB::table('catalogue.conditionnements')->where('id', $k->id)->first();
        });
    }

    /** @return list<array> conditionnements de l'article, le plus grand d'abord */
    public static function lister(string $articleId, bool $actifsSeulement = false): array
    {
        $reference = DB::table('catalogue.articles')->where('id', $articleId)->value('reference');
        $unite = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('a.id', $articleId)->value('u.code');

        return DB::table('catalogue.conditionnements')->where('article_id', $articleId)->when($actifsSeulement, fn ($q) => $q->where('actif', true))
            ->orderByDesc('actif')->orderByDesc('quantite')->get()
            ->map(fn ($k) => self::sortie($k, $reference, $unite))->all();
    }

    public static function sortie(object $k, ?string $reference = null, ?string $unite = null): array
    {
        $reference ??= DB::table('catalogue.articles')->where('id', $k->article_id)->value('reference');

        return [
            'id' => $k->id, 'article_id' => $k->article_id, 'code' => $k->code, 'libelle' => $k->libelle,
            'quantite' => Quantites::nombre($k->quantite), 'unite' => $unite,
            'texte' => trim($k->code.' de '.Quantites::texte(Quantites::milliemes($k->quantite)).' '.($unite ?? '')),
            'code_barres' => $k->code_barres, 'code_etiquette' => self::codeEtiquette($k, $reference),
            'par_defaut' => (bool) $k->par_defaut, 'actif' => (bool) $k->actif,
        ];
    }

    // ------------------------------------------------------------------ saisie par conditionnement

    /**
     * Remplace, dans chaque ligne qui a « conditionnement_id » et « nombre », la quantité en unité de base.
     * $articleAttendu(ligne) : article que la ligne doit concerner quand elle ne le dit pas (ligne de bon de commande…).
     *
     * @param  array<int, mixed>  $lignes
     * @return array<int, mixed>
     */
    public static function convertir(array $lignes, ?callable $articleAttendu = null): array
    {
        foreach ($lignes as $i => $l) {
            if (! is_array($l) || empty($l['conditionnement_id'])) {
                continue;
            }
            $n = $i + 1;
            if (isset($l['quantite']) && $l['quantite'] !== '' && $l['quantite'] !== null) {
                throw ErreurMetier::regle('QUANTITE_EN_DOUBLE', "Ligne {$n} : donnez soit la quantité, soit le conditionnement et le nombre, pas les deux.");
            }
            if (! is_string($l['conditionnement_id']) || ! Str::isUuid($l['conditionnement_id'])) {
                throw ErreurMetier::regle('CONDITIONNEMENT_INCONNU', "Ligne {$n} : conditionnement introuvable.");
            }
            $k = DB::table('catalogue.conditionnements as k')->join('catalogue.articles as a', 'a.id', '=', 'k.article_id')
                ->where('k.id', $l['conditionnement_id'])->first(['k.*', 'a.reference'])
                ?? throw ErreurMetier::regle('CONDITIONNEMENT_INCONNU', "Ligne {$n} : conditionnement introuvable.");
            if (! $k->actif) {
                throw ErreurMetier::regle('CONDITIONNEMENT_INACTIF', "Ligne {$n} : le conditionnement {$k->code} de {$k->reference} est désactivé.");
            }
            $attendu = $l['article_id'] ?? ($articleAttendu ? $articleAttendu($l) : null);
            if ($attendu !== null && strtolower((string) $attendu) !== $k->article_id) {
                throw ErreurMetier::regle('CONDITIONNEMENT_AUTRE_ARTICLE', "Ligne {$n} : le conditionnement {$k->code} est celui de {$k->reference}, "
                    .'pas de l\'article de la ligne.');
            }
            $nombre = $l['nombre'] ?? null;
            if (! is_numeric($nombre) || (float) $nombre <= 0 || Quantites::decimales((string) $nombre) > 3) {
                throw ErreurMetier::regle('NOMBRE_INVALIDE', "Ligne {$n} : indiquez le nombre de {$k->code} (supérieur à zéro).");
            }
            $produit = Quantites::milliemes((string) $nombre) * Quantites::milliemes($k->quantite);
            if ($produit % 1000 !== 0) {
                throw ErreurMetier::regle('NOMBRE_INVALIDE', "Ligne {$n} : {$nombre} {$k->code} ne donne pas une quantité exacte.");
            }
            $lignes[$i] = [...$l, 'quantite' => Quantites::versBase(intdiv($produit, 1000)),
                'quantite_par_conditionnement' => Quantites::nombre($k->quantite)];
            if ($articleAttendu === null) {
                $lignes[$i]['article_id'] = $l['article_id'] ?? $k->article_id;   // sinon la ligne désigne l'article autrement (ligne_id)
            }
        }

        return $lignes;
    }

    /** « 12 CARTON + 5 U » avec le plus grand conditionnement actif ; null si l'article n'en a pas. */
    public static function decomposer(string $articleId, int $milliemes, ?string $unite = null): ?string
    {
        $k = DB::table('catalogue.conditionnements')->where('article_id', $articleId)->where('actif', true)
            ->orderByDesc('par_defaut')->orderByDesc('quantite')->first();
        if ($k === null || $milliemes <= 0) {
            return null;
        }
        $contenu = Quantites::milliemes($k->quantite);
        $entiers = intdiv($milliemes, $contenu);
        $reste = $milliemes - $entiers * $contenu;
        $unite ??= DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')->where('a.id', $articleId)->value('u.code');
        $morceaux = [];
        if ($entiers > 0) {
            $morceaux[] = "{$entiers} {$k->code}";
        }
        if ($reste > 0) {
            $morceaux[] = Quantites::texte($reste).' '.$unite;
        }

        return implode(' + ', $morceaux);
    }

    // ------------------------------------------------------------------ codes-barres

    public static function codeEtiquette(object $k, ?string $reference): string
    {
        return $k->code_barres ?: $reference.self::SEPARATEUR.$k->code;
    }

    /** Conditionnement désigné par un code lu : code-barres du carton, ou « RÉFÉRENCE*CODE » de nos étiquettes. */
    public static function parCode(string $valeur): ?object
    {
        $brut = preg_replace('/\s+/', '', trim($valeur));
        $k = DB::table('catalogue.conditionnements')->where('code_barres', $brut)->first();
        if ($k === null && str_contains($brut, self::SEPARATEUR)) {
            $position = strrpos($brut, self::SEPARATEUR);
            $reference = Texte::code(substr($brut, 0, $position));
            $code = Texte::code(substr($brut, $position + 1));
            $k = DB::table('catalogue.conditionnements as k')->join('catalogue.articles as a', 'a.id', '=', 'k.article_id')
                ->where('a.reference', $reference)->where('k.code', $code)->first(['k.*']);
        }

        return $k;
    }

    /** Un code-barres de carton ne doit désigner ni un autre carton, ni un article (référence, code-barres, ancien code). */
    private static function codeBarresLibre(?string $valeur, ?string $sauf = null): ?string
    {
        $v = $valeur === null ? null : preg_replace('/\s+/', '', $valeur);
        if ($v === null || $v === '') {
            return null;
        }
        $carton = DB::table('catalogue.conditionnements as k')->join('catalogue.articles as a', 'a.id', '=', 'k.article_id')
            ->where('k.code_barres', $v)->when($sauf, fn ($q) => $q->where('k.id', '<>', $sauf))->value('a.reference');
        $article = DB::table('catalogue.articles')->where('reference', $v)->orWhere('code_barres', $v)->value('reference')
            ?? DB::table('catalogue.codes_articles as c')->join('catalogue.articles as a', 'a.id', '=', 'c.article_id')
                ->where('c.code', $v)->value('a.reference');
        if ($carton || $article) {
            throw ErreurMetier::conflit("Le code « {$v} » désigne déjà ".($carton ? "un conditionnement de {$carton}" : "l'article {$article}").'.',
                'CODE_DEJA_UTILISE', ['article' => $carton ?? $article]);
        }

        return $v;
    }
}
