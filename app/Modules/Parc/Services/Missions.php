<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Chauffeur;
use App\Modules\Parc\Models\Mission;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Missions (feuilles de route) : un véhicule, un chauffeur, un objet, une destination, le kilométrage au départ et
 * au retour. Un véhicule ne part pas sans assurance ni visite technique valides, ni avec un chauffeur au permis expiré.
 */
class Missions
{
    public function __construct(private readonly Journal $journal) {}

    /** MIS-PN-26-00012 / ENT-PN-26-00003 : sans trou, par site et par année. */
    public static function numero(string $type, string $siteId): string
    {
        $jour = Dates::aujourdhui();
        $n = DB::selectOne(
            'insert into parc.compteurs (type_numero, site_id, annee, dernier_numero) values (?, ?, ?, 1)
             on conflict (type_numero, site_id, annee) do update set dernier_numero = parc.compteurs.dernier_numero + 1
             returning dernier_numero', [$type, $siteId, $jour->year])->dernier_numero;
        $site = DB::table('socle.sites')->where('id', $siteId)->value('code');

        return sprintf('%s-%s-%02d-%05d', $type, $site, $jour->year % 100, $n);
    }

    public function ouvrir(Connecte $c, array $d): Mission
    {
        return DB::transaction(function () use ($c, $d) {
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            Flotte::siteVisible($c, 'parc.missions.saisir', $v->site_id);
            if ($v->statut !== 'DISPONIBLE') {
                throw ErreurMetier::regle('VEHICULE_INDISPONIBLE', "Le véhicule {$v->immatriculation} est "
                    .mb_strtolower(Flotte::STATUTS[$v->statut]).'.', ['statut' => $v->statut]);
            }
            $ch = Chauffeur::whereKey($d['chauffeur_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Chauffeur introuvable.');
            if (! $ch->actif) {
                throw ErreurMetier::regle('CHAUFFEUR_INACTIF', "{$ch->nom} n'est plus chauffeur actif.");
            }
            $aujourdhui = Dates::aujourdhui()->toDateString();
            if ($ch->date_expiration_permis !== null && $ch->date_expiration_permis->toDateString() < $aujourdhui) {
                throw ErreurMetier::regle('PERMIS_EXPIRE', "Le permis de {$ch->nom} a expiré le ".$ch->date_expiration_permis->format('d/m/Y').'.');
            }
            if (DB::table('parc.missions')->where('chauffeur_id', $ch->id)->where('statut', 'OUVERTE')->exists()) {
                throw ErreurMetier::regle('CHAUFFEUR_EN_MISSION', "{$ch->nom} est déjà en mission.");
            }
            if ($problemes = Flotte::documentsNonValides($v->id, $aujourdhui)) {
                throw ErreurMetier::regle('DOCUMENTS_NON_VALIDES', "Le véhicule {$v->immatriculation} ne peut pas partir : "
                    .implode(', ', $problemes).'.', $problemes);
            }
            $km = $d['km_depart'] ?? $v->kilometrage;
            if ($km < $v->kilometrage) {
                throw ErreurMetier::regle('KM_INCOHERENT', "Le compteur du véhicule indique déjà {$v->kilometrage} km.");
            }

            $m = Mission::create([
                'numero' => self::numero('MIS', $v->site_id),
                'vehicule_id' => $v->id, 'chauffeur_id' => $ch->id, 'site_id' => $v->site_id,
                'objet' => Texte::nettoyer($d['objet']), 'destination' => Texte::nettoyer($d['destination']),
                'depart_le' => now(), 'km_depart' => $km, 'statut' => 'OUVERTE',
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'ouverte_par' => $c->id(),
            ])->refresh();
            $v->forceFill(['statut' => 'EN_MISSION', 'kilometrage' => $km])->save();
            $this->journal->ecrire($c->id(), 'OUVERTURE', 'mission', $m->id,
                apres: ['numero' => $m->numero, 'vehicule' => $v->immatriculation, 'chauffeur' => $ch->nom, 'km_depart' => $km]);

            return $m;
        });
    }

    public function cloturer(Connecte $c, string $id, array $d): Mission
    {
        return DB::transaction(function () use ($c, $id, $d) {
            [$m, $v] = $this->verrouiller($c, $id);
            if ($d['km_retour'] < $m->km_depart) {
                throw ErreurMetier::regle('KM_INCOHERENT', "Le kilométrage au retour ne peut pas être inférieur à celui du départ ({$m->km_depart} km).");
            }
            $m->forceFill(['statut' => 'CLOTUREE', 'retour_le' => now(), 'km_retour' => $d['km_retour'], 'cloturee_par' => $c->id(),
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null) ?? $m->commentaire])->save();
            $v->forceFill(['statut' => 'DISPONIBLE', 'kilometrage' => max($v->kilometrage, $d['km_retour'])])->save();
            $this->journal->ecrire($c->id(), 'CLOTURE', 'mission', $m->id,
                apres: ['numero' => $m->numero, 'km_retour' => $d['km_retour'], 'distance' => $d['km_retour'] - $m->km_depart]);

            return $m;
        });
    }

    public function annuler(Connecte $c, string $id, string $motif): Mission
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            [$m, $v] = $this->verrouiller($c, $id);
            $m->forceFill(['statut' => 'ANNULEE', 'motif_annulation' => $motif, 'cloturee_par' => $c->id()])->save();
            $v->forceFill(['statut' => 'DISPONIBLE'])->save();
            $this->journal->ecrire($c->id(), 'ANNULATION', 'mission', $m->id, apres: ['numero' => $m->numero, 'motif' => $motif]);

            return $m;
        });
    }

    /** @return array{0: Mission, 1: Vehicule} */
    private function verrouiller(Connecte $c, string $id): array
    {
        $m = Mission::whereKey($id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Mission introuvable.');
        Flotte::siteVisible($c, 'parc.missions.saisir', $m->site_id);
        if ($m->statut !== 'OUVERTE') {
            throw ErreurMetier::regle('MISSION_CLOSE', "La mission {$m->numero} est déjà close.");
        }

        return [$m, Vehicule::whereKey($m->vehicule_id)->lockForUpdate()->firstOrFail()];
    }

    // ------------------------------------------------------------------ consultation
    public static function requete(): Builder
    {
        return DB::table('parc.missions as m')
            ->join('parc.vehicules as v', 'v.id', '=', 'm.vehicule_id')
            ->join('parc.chauffeurs as ch', 'ch.id', '=', 'm.chauffeur_id')
            ->join('socle.sites as si', 'si.id', '=', 'm.site_id')
            ->select('m.*', 'v.immatriculation', 'ch.nom as chauffeur', 'si.code as site');
    }

    /** ?site_id=&vehicule_id=&chauffeur_id=&statut=&du=&au= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'parc.consulter', 'm.site_id');
        foreach (['site_id', 'vehicule_id', 'chauffeur_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("m.{$champ}", $v);
            }
        }
        if ($du = $f['du'] ?? null) {
            $q->where('m.depart_le', '>=', $du);
        }
        if ($au = $f['au'] ?? null) {
            $q->where('m.depart_le', '<', Carbon::parse($au)->addDay()->toDateString());
        }

        return $q->orderByDesc('m.depart_le');
    }

    public static function sortie(object $m): array
    {
        return [
            'id' => $m->id, 'numero' => $m->numero, 'statut' => $m->statut, 'site' => $m->site,
            'vehicule_id' => $m->vehicule_id, 'immatriculation' => $m->immatriculation,
            'chauffeur_id' => $m->chauffeur_id, 'chauffeur' => $m->chauffeur,
            'objet' => $m->objet, 'destination' => $m->destination,
            'depart_le' => Carbon::parse($m->depart_le)->toIso8601String(),
            'retour_le' => $m->retour_le ? Carbon::parse($m->retour_le)->toIso8601String() : null,
            'km_depart' => (int) $m->km_depart, 'km_retour' => $m->km_retour === null ? null : (int) $m->km_retour,
            'distance' => $m->km_retour === null ? null : (int) $m->km_retour - (int) $m->km_depart,
            'commentaire' => $m->commentaire, 'motif_annulation' => $m->motif_annulation,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $m = self::requete()->where('m.id', $id)->first();
        if ($m === null || ! $c->droits()->aSurSite('parc.consulter', $m->site_id)) {
            throw ErreurMetier::introuvable('Mission introuvable.');
        }

        return [...self::sortie($m), 'historique' => \App\Modules\Stock\Services\Consultation::historique('mission', $m->id)];
    }
}
