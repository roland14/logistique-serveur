<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Catalogue\Models\Article;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Numéros de série et lots : contrôles, création, changements d'état et liens avec les mouvements.
 * Utilisé par les entrées, sorties, ajustements, déplacements, transferts et annulations.
 */
class Suivi
{
    /** Valeur de lot_id dans la table stocks pour les articles qui ne sont pas suivis par lot. */
    public const SANS_LOT = '00000000-0000-0000-0000-000000000000';

    public const STATUTS = [
        'EN_STOCK' => 'En stock',
        'EN_TRANSIT' => 'En transit',
        'SORTI' => 'Sorti',
        'REBUT' => 'Mis au rebut',
        'PERDU' => 'Perdu',
        'HORS_STOCK' => 'Hors stock (entrée annulée)',
    ];

    /** « sn 12-ab » -> « SN12-AB » : les espaces ne comptent pas, la casse non plus. */
    public static function numero(string $numero): string
    {
        return mb_strtoupper(preg_replace('/\s+/u', '', $numero));
    }

    /** @return array<int, string> */
    public static function numeros(?array $numeros): array
    {
        return array_values(array_filter(array_map(fn ($n) => self::numero((string) $n), $numeros ?? []), fn ($n) => $n !== ''));
    }

    /** Cohérence entre le mode de suivi de l'article et ce qui est saisi sur la ligne. */
    public static function controler(Article $a, int $q, ?string $lot, array $series, bool $entree): void
    {
        if ($a->mode_suivi === 'AUCUN' && ($lot !== null || $series !== [])) {
            throw ErreurMetier::regle('SUIVI_INCOHERENT', "{$a->reference} n'est suivi ni par série ni par lot : ne saisissez ni lot ni numéro de série.");
        }
        if ($a->mode_suivi === 'LOT') {
            if ($series !== []) {
                throw ErreurMetier::regle('SUIVI_INCOHERENT', "{$a->reference} est suivi par lot : saisissez un lot, pas des numéros de série.");
            }
            if ($entree && $lot === null) {
                throw ErreurMetier::regle('LOT_OBLIGATOIRE', "{$a->reference} est suivi par lot : indiquez le numéro de lot.");
            }
        }
        if ($a->mode_suivi === 'SERIE') {
            if ($lot !== null) {
                throw ErreurMetier::regle('SUIVI_INCOHERENT', "{$a->reference} est suivi par numéro de série : pas de lot.");
            }
            if ($q % 1000 !== 0) {
                throw ErreurMetier::regle('QUANTITE_ENTIERE', "{$a->reference} est suivi par numéro de série : quantité entière seulement.");
            }
            if (count($series) !== intdiv($q, 1000)) {
                throw ErreurMetier::regle('SERIES_NOMBRE', "{$a->reference} : ".intdiv($q, 1000).' unité(s) mais '.count($series)
                    .' numéro(s) de série saisi(s). Il faut un numéro par unité.', ['attendus' => intdiv($q, 1000), 'saisis' => count($series)]);
            }
            $doublons = array_keys(array_filter(array_count_values($series), fn ($n) => $n > 1));
            if ($doublons !== []) {
                sort($doublons);
                throw ErreurMetier::regle('SERIES_EN_DOUBLE', "{$a->reference} : numéro(s) saisi(s) deux fois : ".implode(', ', $doublons).'.', $doublons);
            }
        }
    }

    // ------------------------------------------------------------------ lots
    /** Lot existant ou créé à l'entrée. Un article périssable exige une date de péremption pour un nouveau lot. */
    public static function lotPourEntree(Article $a, string $numero, ?string $peremption): string
    {
        $lot = DB::table('stock.lots')->where('article_id', $a->id)->where('numero', $numero)->lockForUpdate()->first();
        if ($lot === null) {
            if ($a->perissable && $peremption === null) {
                throw ErreurMetier::regle('PEREMPTION_OBLIGATOIRE', "{$a->reference} est périssable : indiquez la date de péremption du lot {$numero}.");
            }
            $id = (string) Str::uuid();
            DB::table('stock.lots')->insert(['id' => $id, 'article_id' => $a->id, 'numero' => $numero, 'date_peremption' => $peremption]);

            return $id;
        }
        if ($peremption !== null && $lot->date_peremption !== null && $peremption !== substr($lot->date_peremption, 0, 10)) {
            throw ErreurMetier::regle('PEREMPTION_DIFFERENTE', "Le lot {$numero} de {$a->reference} est déjà enregistré avec la date de "
                .'péremption du '.date('d/m/Y', strtotime($lot->date_peremption)).'.');
        }
        if ($peremption !== null && $lot->date_peremption === null) {
            DB::table('stock.lots')->where('id', $lot->id)->update(['date_peremption' => $peremption, 'modifie_le' => now()]);
        }

        return $lot->id;
    }

    public static function lotExistant(Article $a, string $numero): string
    {
        return DB::table('stock.lots')->where('article_id', $a->id)->where('numero', $numero)->value('id')
            ?? throw ErreurMetier::regle('LOT_INCONNU', "Le lot {$numero} de {$a->reference} n'existe pas.");
    }

    // ------------------------------------------------------------------ séries
    /**
     * Entrée : crée les numéros nouveaux ; un appareil déjà connu (sorti puis revenu) est réutilisé,
     * à condition qu'il ne soit ni en stock ni en route.
     *
     * @return array<int, string> identifiants des séries, dans l'ordre des numéros
     */
    public static function seriesPourEntree(Article $a, array $numeros, string $siteId, string $emplacementId): array
    {
        $existantes = DB::table('stock.series')->where('article_id', $a->id)->whereIn('numero', $numeros)->lockForUpdate()
            ->get()->keyBy('numero');
        $occupees = $existantes->filter(fn ($x) => in_array($x->statut, ['EN_STOCK', 'EN_TRANSIT'], true));
        if ($occupees->isNotEmpty()) {
            throw ErreurMetier::regle('SERIE_DEJA_EN_STOCK', "{$a->reference} : numéro(s) de série déjà présent(s) : "
                .$occupees->map(fn ($x) => "{$x->numero} (".self::ou($x).')')->implode('; ').'.', $occupees->keys()->values()->all());
        }
        $ids = [];
        foreach ($numeros as $n) {
            if ($x = $existantes->get($n)) {
                $ids[] = $x->id;
            } else {
                $ids[] = $id = (string) Str::uuid();
                DB::table('stock.series')->insert(['id' => $id, 'article_id' => $a->id, 'numero' => $n, 'statut' => 'EN_STOCK',
                    'site_id' => $siteId, 'emplacement_id' => $emplacementId]);
            }
        }
        self::changerEtat($ids, 'EN_STOCK', $siteId, $emplacementId);

        return $ids;
    }

    /**
     * Sortie : chaque numéro doit être en stock sur le site (et dans l'emplacement s'il est imposé).
     *
     * @return array<string, array<int, string>> [emplacement_id => [serie_id, …]]
     */
    public static function seriesPourSortie(Article $a, array $numeros, string $siteId, ?string $emplacementId): array
    {
        $trouvees = DB::table('stock.series')->where('article_id', $a->id)->whereIn('numero', $numeros)->lockForUpdate()
            ->get()->keyBy('numero');
        $inconnues = array_values(array_filter($numeros, fn ($n) => ! $trouvees->has($n)));
        if ($inconnues !== []) {
            throw ErreurMetier::regle('SERIE_INCONNUE', "{$a->reference} : numéro(s) de série inconnu(s) : ".implode(', ', $inconnues).'.', $inconnues);
        }
        $absentes = $trouvees->filter(fn ($x) => $x->statut !== 'EN_STOCK' || $x->site_id !== $siteId
            || ($emplacementId !== null && $x->emplacement_id !== $emplacementId));
        if ($absentes->isNotEmpty()) {
            throw ErreurMetier::regle('SERIE_ABSENTE', "{$a->reference} : numéro(s) de série absent(s) de cet endroit : "
                .$absentes->map(fn ($x) => "{$x->numero} (".self::ou($x).')')->implode('; ').'.', $absentes->keys()->values()->all());
        }
        $groupes = [];
        foreach ($numeros as $n) {
            $x = $trouvees->get($n);
            $groupes[$x->emplacement_id][] = $x->id;
        }

        return $groupes;
    }

    public static function changerEtat(array $ids, string $statut, ?string $siteId = null, ?string $emplacementId = null,
                                       ?string $transfertId = null): void
    {
        if ($ids === []) {
            return;
        }
        DB::table('stock.series')->whereIn('id', $ids)->update([
            'statut' => $statut, 'site_id' => $siteId, 'emplacement_id' => $emplacementId, 'transfert_id' => $transfertId,
            'modifie_le' => now(),
        ]);
    }

    public static function lier(string $mouvementId, array $ids): void
    {
        if ($ids !== []) {
            DB::table('stock.mouvement_series')->insert(array_map(fn ($id) => ['mouvement_id' => $mouvementId, 'serie_id' => $id], $ids));
        }
    }

    /** Séries déplacées par un mouvement, verrouillées. */
    public static function duMouvement(string $mouvementId): \Illuminate\Support\Collection
    {
        return DB::table('stock.series as x')
            ->join('stock.mouvement_series as ms', 'ms.serie_id', '=', 'x.id')
            ->where('ms.mouvement_id', $mouvementId)->orderBy('x.numero')->lockForUpdate()
            ->get(['x.id', 'x.numero', 'x.statut', 'x.site_id', 'x.emplacement_id']);
    }

    /** Statut d'un appareil qui sort, selon la nature de la sortie. */
    public static function statutSortie(string $nature): string
    {
        return match ($nature) {
            'REBUT', 'CASSE', 'PEREMPTION' => 'REBUT',
            'PERTE', 'VOL' => 'PERDU',
            'TRANSFERT_SORTIE' => 'EN_TRANSIT',
            'ECART_CONSTATE', 'CORRECTION_SAISIE' => 'HORS_STOCK',
            default => 'SORTI',
        };
    }

    private static function ou(object $x): string
    {
        if ($x->statut === 'EN_STOCK' && $x->site_id) {
            $site = DB::table('socle.sites')->where('id', $x->site_id)->value('code');
            $emplacement = DB::table('stock.emplacements')->where('id', $x->emplacement_id)->value('code');

            return "en stock à {$site}, {$emplacement}";
        }

        return mb_strtolower(self::STATUTS[$x->statut]);
    }
}
