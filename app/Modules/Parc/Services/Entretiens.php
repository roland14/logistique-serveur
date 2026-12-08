<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Entretien;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Mouvements;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Entretiens et réparations. Pendant l'entretien, le véhicule est « en entretien » et ne part pas en mission.
 * À la fin, les pièces prises au magasin passent par un bon de sortie (consommation interne) qui porte le numéro
 * de l'entretien : le stock et le coût du véhicule restent justes.
 */
class Entretiens
{
    public const TYPES = ['VIDANGE' => 'Vidange', 'REVISION' => 'Révision', 'PNEUS' => 'Pneumatiques', 'REPARATION' => 'Réparation', 'AUTRE' => 'Autre'];

    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements) {}

    public function ouvrir(Connecte $c, array $d): Entretien
    {
        return DB::transaction(function () use ($c, $d) {
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            Flotte::siteVisible($c, 'parc.entretiens.gerer', $v->site_id);
            if (in_array($v->statut, ['EN_MISSION', 'EN_ENTRETIEN', 'REFORME'], true)) {
                throw ErreurMetier::regle('VEHICULE_INDISPONIBLE', "Le véhicule {$v->immatriculation} est "
                    .mb_strtolower(Flotte::STATUTS[$v->statut]).'.', ['statut' => $v->statut]);
            }
            $km = $d['kilometrage'] ?? $v->kilometrage;
            if ($km < $v->kilometrage) {
                throw ErreurMetier::regle('KM_INCOHERENT', "Le compteur du véhicule indique déjà {$v->kilometrage} km.");
            }
            $e = Entretien::create([
                'numero' => Missions::numero('ENT', $v->site_id),
                'vehicule_id' => $v->id, 'type_entretien' => $d['type_entretien'], 'description' => Texte::nettoyer($d['description']),
                'garage' => Texte::nettoyer($d['garage'] ?? null), 'date_debut' => Dates::aujourdhui()->toDateString(),
                'kilometrage' => $km, 'statut' => 'EN_COURS', 'ouvert_par' => $c->id(),
            ])->refresh();
            $v->forceFill(['statut' => 'EN_ENTRETIEN', 'kilometrage' => $km])->save();
            $this->journal->ecrire($c->id(), 'OUVERTURE', 'entretien', $e->id,
                apres: ['numero' => $e->numero, 'vehicule' => $v->immatriculation, 'type' => $e->type_entretien]);

            return $e;
        });
    }

    /** $d['pieces'] (facultatif) : [['article_id', 'quantite', 'emplacement_id', 'lot', 'series'], …] pris au magasin du site. */
    public function terminer(Connecte $c, string $id, array $d): Entretien
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $e = Entretien::whereKey($id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Entretien introuvable.');
            $v = Vehicule::whereKey($e->vehicule_id)->lockForUpdate()->firstOrFail();
            Flotte::siteVisible($c, 'parc.entretiens.gerer', $v->site_id);
            if ($e->statut !== 'EN_COURS') {
                throw ErreurMetier::regle('ENTRETIEN_TERMINE', "L'entretien {$e->numero} est déjà terminé.");
            }
            $prochainKm = $d['prochain_km'] ?? null;
            if ($prochainKm !== null && $prochainKm <= $e->kilometrage) {
                throw ErreurMetier::regle('KM_INCOHERENT', 'Le prochain entretien doit être prévu au-delà du kilométrage actuel.');
            }
            $bon = null;
            if (! empty($d['pieces'])) {
                $bon = $this->mouvements->saisirSortie($c, [
                    'site_id' => $v->site_id,
                    'nature' => 'CONSOMMATION_INTERNE',
                    'beneficiaire' => "Véhicule {$v->immatriculation}",
                    'reference_externe' => $e->numero,
                    'projet' => self::TYPES[$e->type_entretien].' : '.$e->description,
                    'confirmer_doublon' => true,
                    'lignes' => $d['pieces'],
                ])->numero;
            }
            $e->forceFill([
                'statut' => 'TERMINE', 'date_fin' => Dates::aujourdhui()->toDateString(),
                'cout_main_oeuvre' => $d['cout_main_oeuvre'] ?? null, 'cout_pieces_externes' => $d['cout_pieces_externes'] ?? null,
                'bon_sortie' => $bon, 'prochain_km' => $prochainKm, 'prochaine_date' => $d['prochaine_date'] ?? null,
                'garage' => Texte::nettoyer($d['garage'] ?? null) ?? $e->garage,
            ])->save();
            $v->forceFill(['statut' => 'DISPONIBLE'])->save();
            $this->journal->ecrire($c->id(), 'FIN', 'entretien', $e->id, apres: ['numero' => $e->numero, 'bon_sortie' => $bon]);

            return $e;
        });
    }

    /** ?site_id=&vehicule_id=&statut= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = DB::table('parc.entretiens as e')->join('parc.vehicules as v', 'v.id', '=', 'e.vehicule_id')
            ->select('e.*', 'v.immatriculation', 'v.site_id');
        $c->droits()->filtrerSites($q, 'parc.consulter', 'v.site_id');
        if ($v = $f['site_id'] ?? null) {
            $q->where('v.site_id', $v);
        }
        foreach (['vehicule_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("e.{$champ}", $v);
            }
        }

        return $q->orderByDesc('e.date_debut')->orderByDesc('e.numero');
    }

    public static function sortie(object $e): array
    {
        return [
            'id' => $e->id, 'numero' => $e->numero, 'vehicule_id' => $e->vehicule_id, 'immatriculation' => $e->immatriculation,
            'type_entretien' => $e->type_entretien, 'libelle_type' => self::TYPES[$e->type_entretien], 'description' => $e->description,
            'garage' => $e->garage, 'date_debut' => substr($e->date_debut, 0, 10), 'date_fin' => $e->date_fin ? substr($e->date_fin, 0, 10) : null,
            'kilometrage' => (int) $e->kilometrage, 'statut' => $e->statut,
            'cout_main_oeuvre' => $e->cout_main_oeuvre === null ? null : (float) $e->cout_main_oeuvre,
            'cout_pieces_externes' => $e->cout_pieces_externes === null ? null : (float) $e->cout_pieces_externes,
            'bon_sortie' => $e->bon_sortie, 'prochain_km' => $e->prochain_km === null ? null : (int) $e->prochain_km,
            'prochaine_date' => $e->prochaine_date ? substr($e->prochaine_date, 0, 10) : null,
        ];
    }

    public static function parId(string $id): array
    {
        return self::sortie(DB::table('parc.entretiens as e')->join('parc.vehicules as v', 'v.id', '=', 'e.vehicule_id')
            ->where('e.id', $id)->first(['e.*', 'v.immatriculation', 'v.site_id']));
    }
}
