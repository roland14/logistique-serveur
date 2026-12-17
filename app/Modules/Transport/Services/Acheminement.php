<?php

namespace App\Modules\Transport\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Comment le matériel voyage : avec nos véhicules (chauffeur de l'entreprise), ou confié à un prestataire — agence de fret
 * routier (compagnie de cars, ex. Océan du Nord), compagnie aérienne, ou autre (fluvial, ferroviaire…).
 * Pour un prestataire : nom du transporteur obligatoire ; n° de bordereau / LTA, lieu de retrait, arrivée prévue, frais.
 */
final class Acheminement
{
    public const MODES = [
        'INTERNE' => 'Nos véhicules',
        'ROUTIER' => 'Transporteur routier',
        'AERIEN' => 'Fret aérien',
        'AUTRE' => 'Autre transporteur',
    ];

    /** Libellé du n° de suivi et du « véhicule » selon le mode. */
    public const LIBELLES = [
        'ROUTIER' => ['suivi' => 'N° de bordereau (colis)', 'vehicule' => 'Car / camion'],
        'AERIEN' => ['suivi' => 'N° de LTA', 'vehicule' => 'N° de vol'],
        'AUTRE' => ['suivi' => 'N° de bordereau', 'vehicule' => 'Moyen de transport'],
        'INTERNE' => ['suivi' => 'N° de suivi', 'vehicule' => 'Véhicule'],
    ];

    private const ACCENTS = ['àâäáãåçéèêëíìîïñóòôöõúùûüýÿ', 'aaaaaaceeeeiiiinooooouuuuyy'];

    private const SANS_ACCENT = "translate(lower(x.transporteur), 'àâäáãåçéèêëíìîïñóòôöõúùûüýÿ', 'aaaaaaceeeeiiiinooooouuuuyy')";

    private static function sansAccent(string $s): string
    {
        $de = mb_str_split(self::ACCENTS[0]);
        $vers = str_split(self::ACCENTS[1]);

        return str_replace($de, $vers, mb_strtolower($s));
    }

    /** Règles de validation communes (formulaires de transfert et de départ d'expédition). */
    public static function regles(): array
    {
        return [
            'mode_transport' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(self::MODES))],
            'transporteur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'vehicule' => ['sometimes', 'nullable', 'string', 'max:60'],
            'chauffeur' => ['sometimes', 'nullable', 'string', 'max:150'],
            'numero_suivi' => ['sometimes', 'nullable', 'string', 'max:60'],
            'frais_transport' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999999'],
            'telephone_transporteur' => ['sometimes', 'nullable', 'string', 'max:40'],
            'lieu_retrait' => ['sometimes', 'nullable', 'string', 'max:200'],
            'arrivee_prevue' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    public static function externe(?string $mode): bool
    {
        return $mode !== null && $mode !== 'INTERNE';
    }

    /**
     * Valeurs nettoyées et contrôlées. Prestataire : transporteur obligatoire. Arrivée prévue : pas avant le départ.
     *
     * @return array{mode_transport: string, transporteur: ?string, vehicule: ?string, chauffeur: ?string, numero_suivi: ?string,
     *     frais_transport: ?float, telephone_transporteur: ?string, lieu_retrait: ?string, arrivee_prevue: ?string}
     */
    public static function controler(array $d, CarbonImmutable|string $depart): array
    {
        $mode = ($d['mode_transport'] ?? null) ?: 'INTERNE';
        isset(self::MODES[$mode]) || throw ErreurMetier::regle('MODE_TRANSPORT', 'Mode de transport inconnu.');
        $v = [
            'mode_transport' => $mode,
            'transporteur' => Texte::nettoyer($d['transporteur'] ?? null),
            'vehicule' => Texte::nettoyer($d['vehicule'] ?? null),
            'chauffeur' => Texte::nettoyer($d['chauffeur'] ?? null),
            'numero_suivi' => Texte::nettoyer($d['numero_suivi'] ?? null),
            'frais_transport' => isset($d['frais_transport']) && $d['frais_transport'] !== '' ? round((float) $d['frais_transport'], 2) : null,
            'telephone_transporteur' => Texte::nettoyer($d['telephone_transporteur'] ?? null),
            'lieu_retrait' => Texte::nettoyer($d['lieu_retrait'] ?? null),
            'arrivee_prevue' => ($d['arrivee_prevue'] ?? null) ?: null,
        ];
        if (self::externe($mode) && $v['transporteur'] === null) {
            throw ErreurMetier::regle('TRANSPORTEUR_OBLIGATOIRE',
                'Indiquez le transporteur ('.mb_strtolower(self::MODES[$mode]).') : la compagnie ou l\'agence à qui le matériel est confié.');
        }
        $jour = is_string($depart) ? substr($depart, 0, 10) : $depart->toDateString();
        if ($v['arrivee_prevue'] !== null && $v['arrivee_prevue'] < $jour) {
            throw ErreurMetier::regle('ARRIVEE_AVANT_DEPART', "L'arrivée prévue ne peut pas être avant le départ.");
        }

        return $v;
    }

    /** Champs lisibles pour les écrans et les documents. */
    public static function sortie(object $x): array
    {
        // Ancienne expédition partie avec une mission (avant ce lot) : nos véhicules
        $mode = $x->mode_transport ?? (empty($x->mission_id) ? null : 'INTERNE');

        return [
            'mode_transport' => $mode,
            'libelle_mode_transport' => $mode ? self::MODES[$mode] : null,
            'externe' => self::externe($mode),
            'numero_suivi' => $x->numero_suivi ?? null,
            'frais_transport' => isset($x->frais_transport) ? (float) $x->frais_transport : null,
            'telephone_transporteur' => $x->telephone_transporteur ?? null,
            'lieu_retrait' => $x->lieu_retrait ?? null,
            'arrivee_prevue' => isset($x->arrivee_prevue) ? substr((string) $x->arrivee_prevue, 0, 10) : null,
        ];
    }

    /**
     * Transporteurs déjà utilisés (pour proposer le nom en tapant) : les plus fréquents d'abord, filtrés par mode.
     *
     * @return list<array{nom: string, mode_transport: string, telephone: ?string, nb: int}>
     */
    public static function transporteurs(?string $mode, ?string $recherche): array
    {
        $union = DB::table('stock.transferts')->whereNotNull('transporteur')
            ->select('transporteur', 'mode_transport', 'telephone_transporteur', 'cree_le')
            ->unionAll(DB::table('transport.expeditions')->whereNotNull('transporteur')->whereNotNull('mode_transport')
                ->select('transporteur', 'mode_transport', 'telephone_transporteur', 'cree_le'));
        $q = DB::query()->fromSub($union, 'x')
            ->when($mode, fn ($q) => $q->where('x.mode_transport', $mode))
            // « ocean » trouve « Océan du Nord » ; « Ocean du Nord » et « Océan du Nord » ne font qu'un
            ->when(trim((string) $recherche) !== '', fn ($q) => $q->whereRaw(self::SANS_ACCENT.' like ?',
                ['%'.addcslashes(self::sansAccent(trim((string) $recherche)), '%_\\').'%']))
            ->groupByRaw(self::SANS_ACCENT)
            ->selectRaw('min(x.transporteur) as nom, min(x.mode_transport) as mode_transport,
                (array_agg(x.telephone_transporteur order by x.cree_le desc) filter (where x.telephone_transporteur is not null))[1] as telephone,
                count(*) as nb')
            ->orderByDesc('nb')->orderBy('nom')->limit(15);

        return $q->get()->map(fn ($r) => ['nom' => $r->nom, 'mode_transport' => $r->mode_transport, 'telephone' => $r->telephone,
            'nb' => (int) $r->nb])->all();
    }
}
