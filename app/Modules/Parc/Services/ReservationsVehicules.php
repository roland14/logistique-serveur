<?php

namespace App\Modules\Parc\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Réservation des véhicules de pool : un agent demande un véhicule pour un créneau ; le gestionnaire du parc confirme
 * en attribuant un véhicule (et un chauffeur), sans chevauchement avec une autre réservation confirmée ; au départ,
 * la réservation devient une mission (mêmes contrôles : documents, permis, véhicule disponible).
 * DEMANDEE → CONFIRMEE → UTILISEE ; DEMANDEE ou CONFIRMEE → REFUSEE ou ANNULEE.
 */
class ReservationsVehicules
{
    public const STATUTS = ['DEMANDEE' => 'Demandée', 'CONFIRMEE' => 'Confirmée', 'REFUSEE' => 'Refusée', 'ANNULEE' => 'Annulée',
        'UTILISEE' => 'Utilisée'];

    public function __construct(private readonly Journal $journal, private readonly Missions $missions) {}

    public function demander(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        Flotte::siteVisible($c, 'parc.reservations.demander', $siteId);
        [$debut, $fin] = self::creneau($d['debut'], $d['fin']);

        return DB::transaction(function () use ($c, $d, $siteId, $debut, $fin) {
            $id = (string) Str::uuid();
            DB::table('parc.reservations')->insert(['id' => $id, 'site_id' => $siteId, 'demandeur_id' => $c->id(),
                'motif' => Texte::nettoyer($d['motif']), 'destination' => Texte::nettoyer($d['destination']), 'debut' => $debut, 'fin' => $fin,
                'passagers' => $d['passagers'] ?? 1, 'avec_chauffeur' => (bool) ($d['avec_chauffeur'] ?? true),
                'type_vehicule' => $d['type_vehicule'] ?? null, 'statut' => 'DEMANDEE']);
            $this->journal->ecrire($c->id(), 'DEMANDE', 'reservation', $id, apres: ['debut' => $debut->toIso8601String(), 'destination' => $d['destination']]);

            return $id;
        });
    }

    /** Attribue un véhicule (et un chauffeur) : refusé s'il est déjà réservé sur une partie du créneau. */
    public function confirmer(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $r = $this->verrouiller($c, $id, 'parc.reservations.gerer', ['DEMANDEE', 'CONFIRMEE']);
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            if ($v->site_id !== $r->site_id) {
                throw ErreurMetier::regle('VEHICULE_AUTRE_SITE', "Le véhicule {$v->immatriculation} n'est pas du site de la réservation.");
            }
            if (in_array($v->statut, ['REFORME', 'IMMOBILISE'], true)) {
                throw ErreurMetier::regle('VEHICULE_INDISPONIBLE', "Le véhicule {$v->immatriculation} est ".mb_strtolower(Flotte::STATUTS[$v->statut]).'.');
            }
            if ($conflit = self::conflit($v->id, $r->debut, $r->fin, $r->id)) {
                throw ErreurMetier::conflit("{$v->immatriculation} est déjà réservé de ".self::heure($conflit->debut).' à '.self::heure($conflit->fin)
                    ." ({$conflit->destination}).", 'VEHICULE_DEJA_RESERVE', ['reservation_id' => $conflit->id]);
            }
            if ($chauffeur = $d['chauffeur_id'] ?? null) {
                $ch = DB::table('parc.chauffeurs')->where('id', $chauffeur)->first() ?? throw ErreurMetier::introuvable('Chauffeur introuvable.');
                if (! $ch->actif) {
                    throw ErreurMetier::regle('CHAUFFEUR_INACTIF', "{$ch->nom} n'est plus chauffeur actif.");
                }
                if (DB::table('parc.reservations')->where('chauffeur_id', $chauffeur)->where('statut', 'CONFIRMEE')->where('id', '<>', $id)
                    ->where('debut', '<', $r->fin)->where('fin', '>', $r->debut)->exists()) {
                    throw ErreurMetier::conflit("{$ch->nom} conduit déjà sur une partie de ce créneau.", 'CHAUFFEUR_DEJA_RESERVE');
                }
            }
            DB::table('parc.reservations')->where('id', $id)->update(['statut' => 'CONFIRMEE', 'vehicule_id' => $v->id,
                'chauffeur_id' => $d['chauffeur_id'] ?? null, 'traitee_par' => $c->id(), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'CONFIRMATION', 'reservation', $id, apres: ['vehicule' => $v->immatriculation]);
        });
    }

    public function refuser(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $this->verrouiller($c, $id, 'parc.reservations.gerer', ['DEMANDEE', 'CONFIRMEE']);
            DB::table('parc.reservations')->where('id', $id)->update(['statut' => 'REFUSEE', 'motif_refus' => Texte::nettoyer($motif),
                'traitee_par' => $c->id(), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'REFUS', 'reservation', $id, apres: ['motif' => $motif]);
        });
    }

    /** Par le demandeur, ou par le gestionnaire. */
    public function annuler(Connecte $c, string $id): void
    {
        DB::transaction(function () use ($c, $id) {
            $r = DB::table('parc.reservations')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Réservation introuvable.');
            if ($r->demandeur_id !== $c->id()) {
                Flotte::siteVisible($c, 'parc.reservations.gerer', $r->site_id);
            }
            self::exigerStatut($r, ['DEMANDEE', 'CONFIRMEE']);
            DB::table('parc.reservations')->where('id', $id)->update(['statut' => 'ANNULEE', 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ANNULATION', 'reservation', $id);
        });
    }

    /** Départ : la réservation confirmée devient une mission (chauffeur attribué, ou celui donné maintenant). */
    public function demarrer(Connecte $c, string $id, array $d): string
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $r = $this->verrouiller($c, $id, 'parc.missions.saisir', ['CONFIRMEE']);
            $chauffeur = $d['chauffeur_id'] ?? $r->chauffeur_id
                ?? throw ErreurMetier::regle('CHAUFFEUR_OBLIGATOIRE', 'Indiquez le chauffeur pour ouvrir la mission.');
            $m = $this->missions->ouvrir($c, ['vehicule_id' => $r->vehicule_id, 'chauffeur_id' => $chauffeur,
                'objet' => $r->motif, 'destination' => $r->destination, 'km_depart' => $d['km_depart'] ?? null,
                'commentaire' => 'Réservation du '.self::heure($r->debut).' au '.self::heure($r->fin)]);
            DB::table('parc.reservations')->where('id', $id)->update(['statut' => 'UTILISEE', 'mission_id' => $m->id,
                'chauffeur_id' => $chauffeur, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'DEPART', 'reservation', $id, apres: ['mission' => $m->numero]);

            return $m->id;
        });
    }

    // ------------------------------------------------------------------ disponibilités et planning

    /** Véhicules du site libres sur tout le créneau (ni réformés, ni immobilisés, ni réservés). */
    public function disponibles(Connecte $c, string $siteId, string $debut, string $fin, ?string $type = null): array
    {
        Flotte::siteVisible($c, 'parc.reservations.demander', $siteId);
        [$d, $f] = self::creneau($debut, $fin, futurSeulement: false);

        return DB::table('parc.vehicules as v')->where('v.site_id', $siteId)->whereNotIn('v.statut', ['REFORME', 'IMMOBILISE'])
            ->when($type, fn ($q) => $q->where('v.type_vehicule', $type))
            ->whereNotExists(fn ($e) => $e->selectRaw('1')->from('parc.reservations as r')->whereColumn('r.vehicule_id', 'v.id')
                ->where('r.statut', 'CONFIRMEE')->where('r.debut', '<', $f)->where('r.fin', '>', $d))
            ->orderBy('v.immatriculation')->get(['v.id', 'v.immatriculation', 'v.marque', 'v.modele', 'v.type_vehicule', 'v.statut'])
            ->map(fn ($v) => (array) $v)->all();
    }

    /** ?site_id=&du=&au=&statut=&miennes=1 */
    public function lister(Connecte $c, array $f): array
    {
        $q = DB::table('parc.reservations as r')->join('socle.sites as si', 'si.id', '=', 'r.site_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'r.demandeur_id')
            ->leftJoin('parc.vehicules as v', 'v.id', '=', 'r.vehicule_id')
            ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 'r.chauffeur_id')
            ->leftJoin('parc.missions as m', 'm.id', '=', 'r.mission_id')
            ->select('r.*', 'si.code as site', 'u.nom_complet as demandeur', 'v.immatriculation', 'ch.nom as chauffeur', 'm.numero as mission');
        if ($f['miennes'] ?? false) {
            $q->where('r.demandeur_id', $c->id());
        } else {
            $sites = $c->droits()->sites('parc.consulter');
            if ($sites !== '*') {
                $q->where(fn ($w) => $w->whereIn('r.site_id', $sites)->orWhere('r.demandeur_id', $c->id()));
            }
        }
        foreach (['site_id', 'statut', 'vehicule_id'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("r.{$champ}", $v);
            }
        }
        if ($v = $f['du'] ?? null) {
            $q->where('r.fin', '>=', Carbon::parse($v)->startOfDay());
        }
        if ($v = $f['au'] ?? null) {
            $q->where('r.debut', '<=', Carbon::parse($v)->endOfDay());
        }

        return $q->orderBy('r.debut')->limit(500)->get()->map(fn ($r) => self::sortie($r))->all();
    }

    public static function sortie(object $r): array
    {
        return [
            'id' => $r->id, 'site_id' => $r->site_id, 'site' => $r->site, 'demandeur_id' => $r->demandeur_id, 'demandeur' => $r->demandeur,
            'motif' => $r->motif, 'destination' => $r->destination,
            'debut' => Carbon::parse($r->debut)->toIso8601String(), 'fin' => Carbon::parse($r->fin)->toIso8601String(),
            'passagers' => (int) $r->passagers, 'avec_chauffeur' => (bool) $r->avec_chauffeur, 'type_vehicule' => $r->type_vehicule,
            'vehicule_id' => $r->vehicule_id, 'immatriculation' => $r->immatriculation, 'chauffeur_id' => $r->chauffeur_id, 'chauffeur' => $r->chauffeur,
            'statut' => $r->statut, 'libelle_statut' => self::STATUTS[$r->statut], 'motif_refus' => $r->motif_refus,
            'mission_id' => $r->mission_id, 'mission' => $r->mission,
        ];
    }

    // ------------------------------------------------------------------ outils

    /** @return array{0: Carbon, 1: Carbon} */
    private static function creneau(string $debut, string $fin, bool $futurSeulement = true): array
    {
        $d = Carbon::parse($debut);
        $f = Carbon::parse($fin);
        if ($f <= $d) {
            throw ErreurMetier::regle('CRENEAU_INVALIDE', 'La fin doit être après le début.');
        }
        if ($futurSeulement && $f->isPast()) {
            throw ErreurMetier::regle('CRENEAU_PASSE', 'Ce créneau est déjà passé.');
        }
        if ($d->diffInDays($f) > 31) {
            throw ErreurMetier::regle('CRENEAU_TROP_LONG', 'Une réservation dure au plus 31 jours : au-delà, affectez le véhicule.');
        }

        return [$d, $f];
    }

    private static function conflit(string $vehiculeId, string $debut, string $fin, string $sauf): ?object
    {
        return DB::table('parc.reservations')->where('vehicule_id', $vehiculeId)->where('statut', 'CONFIRMEE')->where('id', '<>', $sauf)
            ->where('debut', '<', $fin)->where('fin', '>', $debut)->orderBy('debut')->first();
    }

    private function verrouiller(Connecte $c, string $id, string $permission, array $statuts): object
    {
        $r = DB::table('parc.reservations')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Réservation introuvable.');
        Flotte::siteVisible($c, $permission, $r->site_id);
        self::exigerStatut($r, $statuts);

        return $r;
    }

    private static function exigerStatut(object $r, array $statuts): void
    {
        if (! in_array($r->statut, $statuts, true)) {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', 'Cette réservation est « '.mb_strtolower(self::STATUTS[$r->statut])
                .' » : cette action n\'est plus possible.', ['statut' => $r->statut]);
        }
    }

    private static function heure(string $horodatage): string
    {
        return Carbon::parse($horodatage)->setTimezone('Africa/Brazzaville')->format('d/m/Y H:i');
    }
}
