<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sinistres : accident, vol, incendie, bris de glace, vandalisme. Déclaration (le véhicule peut être immobilisé),
 * suivi avec l'assurance (déclaration, dossier, expertise, franchise, indemnité), lien avec l'entretien de réparation,
 * clôture (le véhicule redevient disponible, ou est réformé en cas de perte totale ou de vol).
 * Le code CIMA laisse 5 jours ouvrés pour déclarer un sinistre à l'assureur : une alerte part au bout de 2 jours.
 */
class Sinistres
{
    public const TYPES = ['ACCIDENT' => 'Accident', 'VOL' => 'Vol', 'INCENDIE' => 'Incendie', 'BRIS_GLACE' => 'Bris de glace',
        'VANDALISME' => 'Vandalisme', 'AUTRE' => 'Autre'];

    public const STATUTS = ['DECLARE' => 'Déclaré', 'EN_EXPERTISE' => 'En expertise', 'EN_REPARATION' => 'En réparation', 'CLOS' => 'Clos'];

    private const SUIVI = ['statut', 'responsabilite', 'declare_assurance_le', 'dossier_assurance', 'montant_estime', 'franchise',
        'rapport_police', 'constat_amiable', 'tiers_implique', 'tiers', 'blesses'];

    public function __construct(private readonly Journal $journal) {}

    public function declarer(Connecte $c, array $d): string
    {
        return DB::transaction(function () use ($c, $d) {
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            Flotte::siteVisible($c, 'parc.sinistres.gerer', $v->site_id);
            if ($v->statut === 'REFORME') {
                throw ErreurMetier::regle('VEHICULE_REFORME', "Le véhicule {$v->immatriculation} est réformé.");
            }
            $survenu = Carbon::parse($d['survenu_le']);
            if ($survenu->isFuture()) {
                throw ErreurMetier::regle('DATE_FUTURE', 'La date du sinistre ne peut pas être dans le futur.');
            }
            // La mission en cours (ou celle de ce moment) et son chauffeur, si on ne les donne pas
            $mission = ($d['mission_id'] ?? null)
                ? DB::table('parc.missions')->where('id', $d['mission_id'])->where('vehicule_id', $v->id)->first()
                    ?? throw ErreurMetier::regle('MISSION_AUTRE_VEHICULE', 'Cette mission n\'est pas celle de ce véhicule.')
                : DB::table('parc.missions')->where('vehicule_id', $v->id)->where('depart_le', '<=', $survenu)
                    ->where(fn ($w) => $w->whereNull('retour_le')->orWhere('retour_le', '>=', $survenu))->where('statut', '<>', 'ANNULEE')
                    ->orderByDesc('depart_le')->first();
            $immobilise = $d['type_sinistre'] === 'VOL' || (bool) ($d['immobilise'] ?? false);

            $id = (string) Str::uuid();
            $numero = Missions::numero('SIN', $v->site_id);
            DB::table('parc.sinistres')->insert([
                'id' => $id, 'numero' => $numero, 'vehicule_id' => $v->id, 'site_id' => $v->site_id,
                'chauffeur_id' => $d['chauffeur_id'] ?? $mission?->chauffeur_id, 'mission_id' => $mission?->id,
                'type_sinistre' => $d['type_sinistre'], 'survenu_le' => $survenu, 'lieu' => Texte::nettoyer($d['lieu']),
                'description' => Texte::nettoyer($d['description']), 'blesses' => (bool) ($d['blesses'] ?? false),
                'tiers_implique' => (bool) ($d['tiers_implique'] ?? false), 'tiers' => Texte::nettoyer($d['tiers'] ?? null),
                'constat_amiable' => (bool) ($d['constat_amiable'] ?? false), 'rapport_police' => Texte::nettoyer($d['rapport_police'] ?? null),
                'responsabilite' => $d['responsabilite'] ?? 'INCONNUE', 'immobilise' => $immobilise,
                'montant_estime' => $d['montant_estime'] ?? null, 'statut' => 'DECLARE', 'declare_par' => $c->id(),
            ]);
            if ($immobilise && $v->statut === 'DISPONIBLE') {
                $v->forceFill(['statut' => 'IMMOBILISE'])->save();
            }
            $this->journal->ecrire($c->id(), 'DECLARATION', 'sinistre', $id, apres: ['numero' => $numero, 'vehicule' => $v->immatriculation,
                'type' => $d['type_sinistre'], 'blesses' => (bool) ($d['blesses'] ?? false), 'immobilise' => $immobilise]);

            return $id;
        });
    }

    /** Suivi : expertise, réparation, assurance, responsabilité ; lien avec l'entretien de réparation. */
    public function suivre(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $s = $this->verrouiller($c, $id);
            $champs = array_intersect_key($d, array_flip(self::SUIVI));
            if (isset($champs['statut']) && ! in_array($champs['statut'], ['DECLARE', 'EN_EXPERTISE', 'EN_REPARATION'], true)) {
                throw ErreurMetier::regle('STATUT_INVALIDE', 'Un sinistre se clôt avec l\'action « clore ».');
            }
            if (($d['declare_assurance_le'] ?? null) && $d['declare_assurance_le'] > Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_FUTURE', 'La date de déclaration à l\'assurance ne peut pas être dans le futur.');
            }
            if (array_key_exists('entretien_id', $d)) {
                if ($d['entretien_id'] !== null && ! DB::table('parc.entretiens')->where('id', $d['entretien_id'])->where('vehicule_id', $s->vehicule_id)->exists()) {
                    throw ErreurMetier::regle('ENTRETIEN_AUTRE_VEHICULE', 'Cet entretien n\'est pas celui de ce véhicule.');
                }
                $champs['entretien_id'] = $d['entretien_id'];
            }
            foreach (['tiers', 'dossier_assurance', 'rapport_police'] as $texte) {
                if (array_key_exists($texte, $champs)) {
                    $champs[$texte] = Texte::nettoyer($champs[$texte]);
                }
            }
            DB::table('parc.sinistres')->where('id', $id)->update([...$champs, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'SUIVI', 'sinistre', $id, apres: ['numero' => $s->numero, ...$champs]);
        });
    }

    /** Clôture : indemnité reçue, conclusion ; le véhicule redevient disponible, ou est réformé (perte totale, vol). */
    public function clore(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $s = $this->verrouiller($c, $id);
            $v = Vehicule::whereKey($s->vehicule_id)->lockForUpdate()->firstOrFail();
            DB::table('parc.sinistres')->where('id', $id)->update(['statut' => 'CLOS', 'conclusion' => Texte::nettoyer($d['conclusion']),
                'montant_indemnise' => $d['montant_indemnise'] ?? null, 'responsabilite' => $d['responsabilite'] ?? $s->responsabilite,
                'clos_par' => $c->id(), 'modifie_le' => now()]);
            if ($d['reformer'] ?? false) {
                if ($v->statut === 'EN_MISSION') {
                    throw ErreurMetier::regle('VEHICULE_EN_MISSION', "Clôturez d'abord la mission en cours de {$v->immatriculation}.");
                }
                DB::table('parc.cartes_carburant')->where('vehicule_id', $v->id)->where('statut', 'ACTIVE')
                    ->update(['statut' => 'BLOQUEE', 'commentaire' => "Véhicule réformé (sinistre {$s->numero})", 'modifie_le' => now()]);
                $v->forceFill(['statut' => 'REFORME'])->save();
            } elseif ($v->statut === 'IMMOBILISE' && ! DB::table('parc.sinistres')->where('vehicule_id', $v->id)->where('id', '<>', $id)
                ->where('immobilise', true)->where('statut', '<>', 'CLOS')->exists()) {
                $v->forceFill(['statut' => 'DISPONIBLE'])->save();
            }
            $this->journal->ecrire($c->id(), 'CLOTURE', 'sinistre', $id, apres: ['numero' => $s->numero,
                'montant_indemnise' => $d['montant_indemnise'] ?? null, 'reforme' => (bool) ($d['reformer'] ?? false)]);
        });
    }

    private function verrouiller(Connecte $c, string $id): object
    {
        $s = DB::table('parc.sinistres')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Sinistre introuvable.');
        Flotte::siteVisible($c, 'parc.sinistres.gerer', $s->site_id);
        if ($s->statut === 'CLOS') {
            throw ErreurMetier::regle('SINISTRE_CLOS', "Le sinistre {$s->numero} est clos.");
        }

        return $s;
    }

    // ------------------------------------------------------------------ consultation

    private static function requete()
    {
        return DB::table('parc.sinistres as s')->join('parc.vehicules as v', 'v.id', '=', 's.vehicule_id')
            ->join('socle.sites as si', 'si.id', '=', 's.site_id')
            ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 's.chauffeur_id')
            ->leftJoin('parc.missions as m', 'm.id', '=', 's.mission_id')
            ->leftJoin('parc.entretiens as e', 'e.id', '=', 's.entretien_id')
            ->select('s.*', 'v.immatriculation', 'si.code as site', 'ch.nom as chauffeur', 'm.numero as mission', 'e.numero as entretien');
    }

    /** ?site_id=&vehicule_id=&statut=&ouverts=1 */
    public function lister(Connecte $c, array $f): array
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'parc.consulter', 's.site_id');
        foreach (['site_id', 'vehicule_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("s.{$champ}", $v);
            }
        }
        if ($f['ouverts'] ?? false) {
            $q->where('s.statut', '<>', 'CLOS');
        }

        return $q->orderByDesc('s.survenu_le')->limit(500)->get()->map(fn ($s) => self::sortie($s))->all();
    }

    public function detail(Connecte $c, string $id): array
    {
        $s = self::requete()->where('s.id', $id)->first();
        if ($s === null || ! $c->droits()->aSurSite('parc.consulter', $s->site_id)) {
            throw ErreurMetier::introuvable('Sinistre introuvable.');
        }

        return [...self::sortie($s), 'historique' => Consultation::historique('sinistre', $id)];
    }

    public static function sortie(object $s): array
    {
        $nombre = fn ($v) => $v === null ? null : (float) $v;

        return [
            'id' => $s->id, 'numero' => $s->numero, 'vehicule_id' => $s->vehicule_id, 'immatriculation' => $s->immatriculation,
            'site_id' => $s->site_id, 'site' => $s->site, 'chauffeur_id' => $s->chauffeur_id, 'chauffeur' => $s->chauffeur,
            'mission_id' => $s->mission_id, 'mission' => $s->mission, 'type_sinistre' => $s->type_sinistre, 'libelle_type' => self::TYPES[$s->type_sinistre],
            'survenu_le' => Carbon::parse($s->survenu_le)->toIso8601String(), 'lieu' => $s->lieu, 'description' => $s->description,
            'blesses' => (bool) $s->blesses, 'tiers_implique' => (bool) $s->tiers_implique, 'tiers' => $s->tiers,
            'constat_amiable' => (bool) $s->constat_amiable, 'rapport_police' => $s->rapport_police, 'responsabilite' => $s->responsabilite,
            'immobilise' => (bool) $s->immobilise,
            'declare_assurance_le' => $s->declare_assurance_le ? substr($s->declare_assurance_le, 0, 10) : null,
            'dossier_assurance' => $s->dossier_assurance, 'montant_estime' => $nombre($s->montant_estime), 'franchise' => $nombre($s->franchise),
            'montant_indemnise' => $nombre($s->montant_indemnise), 'entretien_id' => $s->entretien_id, 'entretien' => $s->entretien,
            'statut' => $s->statut, 'libelle_statut' => self::STATUTS[$s->statut], 'conclusion' => $s->conclusion,
        ];
    }
}
