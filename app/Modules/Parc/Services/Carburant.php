<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carburant : saisie des pleins et contrôle à la saisie.
 *
 * Refusé (impossible) :
 *  - plus de litres que la capacité du réservoir ;
 *  - kilométrage inférieur ou égal à celui du plein précédent.
 * Signalé (suspect, enregistré mais visible dans les alertes et l'audit) :
 *  - consommation supérieure de plus de 30 % à la moyenne habituelle du véhicule ;
 *  - deux pleins le même jour pour le même véhicule ;
 *  - prix au litre éloigné de plus de 20 % du prix habituel (même carburant, 90 derniers jours) ;
 *  - plein d'un véhicule immobilisé ou en entretien.
 * Consommation calculée par la méthode du « plein à plein » : litres du plein / km parcourus depuis le précédent.
 */
class Carburant
{
    public const SEUIL_CONSOMMATION = 1.30;

    public const SEUIL_PRIX = 0.20;

    public function __construct(private readonly Journal $journal) {}

    public function saisir(Connecte $c, array $d): array
    {
        return DB::transaction(function () use ($c, $d) {
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            Flotte::siteVisible($c, 'parc.missions.saisir', $v->site_id);
            if ($v->statut === 'REFORME') {
                throw ErreurMetier::regle('VEHICULE_REFORME', "Le véhicule {$v->immatriculation} est réformé.");
            }
            $jour = $d['date_plein'] ?? Dates::aujourdhui()->toDateString();
            if ($jour > Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_FUTURE', 'La date du plein ne peut pas être dans le futur.');
            }
            $litres = round((float) $d['litres'], 2);
            if ($v->capacite_reservoir !== null && $litres > (float) $v->capacite_reservoir) {
                throw ErreurMetier::regle('LITRES_SUPERIEURS_RESERVOIR', "{$litres} L dépasse la capacité du réservoir de {$v->immatriculation} "
                    ."({$v->capacite_reservoir} L).", ['capacite' => (float) $v->capacite_reservoir]);
            }
            $precedent = DB::table('parc.pleins')->where('vehicule_id', $v->id)->where('annule', false)
                ->orderByDesc('kilometrage')->first(['kilometrage', 'date_plein']);
            $km = (int) $d['kilometrage'];
            if ($precedent !== null && $km <= (int) $precedent->kilometrage) {
                throw ErreurMetier::regle('KM_INCOHERENT', "Le plein précédent a été fait à {$precedent->kilometrage} km : le kilométrage "
                    .'doit être supérieur.', ['km_precedent' => (int) $precedent->kilometrage]);
            }

            $carte = Cartes::controlerPourPlein($d['carte_id'] ?? null, $v, $jour);

            $consommation = $precedent !== null ? round($litres * 100 / ($km - (int) $precedent->kilometrage), 2) : null;
            $anomalies = self::anomalies($v, $jour, $litres, (float) $d['montant'], $consommation);
            if ($carte !== null && ($alerte = Cartes::depassementPlafond($carte, $jour, (float) $d['montant'])) !== null) {
                $anomalies[] = $alerte;
            }

            $id = (string) Str::uuid();
            DB::table('parc.pleins')->insert([
                'id' => $id, 'vehicule_id' => $v->id, 'chauffeur_id' => $d['chauffeur_id'] ?? null, 'mission_id' => $d['mission_id'] ?? null,
                'date_plein' => $jour, 'kilometrage' => $km, 'litres' => $litres, 'montant' => round((float) $d['montant'], 2),
                'station' => Texte::nettoyer($d['station'] ?? null), 'numero_ticket' => Texte::nettoyer($d['numero_ticket'] ?? null),
                'consommation' => $consommation, 'anomalies' => $anomalies ? implode("\n", $anomalies) : null, 'saisi_par' => $c->id(),
                'carte_id' => $carte?->id,
            ]);
            if ($km > $v->kilometrage) {
                $v->forceFill(['kilometrage' => $km])->save();
            }
            $this->journal->ecrire($c->id(), 'PLEIN', 'vehicule', $v->id,
                apres: ['plein' => $id, 'litres' => $litres, 'km' => $km, 'anomalies' => $anomalies]);

            return self::sortie(self::requete()->where('p.id', $id)->first());
        });
    }

    /** @return array<int, string> */
    private static function anomalies(Vehicule $v, string $jour, float $litres, float $montant, ?float $consommation): array
    {
        $anomalies = [];
        $moyenne = self::moyenne($v->id);
        if ($consommation !== null && $moyenne !== null && $consommation > $moyenne * self::SEUIL_CONSOMMATION) {
            $anomalies[] = "Consommation de {$consommation} L/100 km, au-dessus de la moyenne du véhicule ({$moyenne} L/100 km).";
        }
        if (DB::table('parc.pleins')->where('vehicule_id', $v->id)->where('annule', false)->where('date_plein', $jour)->exists()) {
            $anomalies[] = 'Deuxième plein le même jour pour ce véhicule.';
        }
        $prixHabituel = DB::table('parc.pleins as p')->join('parc.vehicules as x', 'x.id', '=', 'p.vehicule_id')
            ->where('x.energie', $v->energie)->where('p.annule', false)
            ->where('p.date_plein', '>=', Dates::jour($jour)->subDays(90)->toDateString())
            ->selectRaw('sum(p.montant) / nullif(sum(p.litres), 0) as prix')->value('prix');
        if ($prixHabituel !== null && $litres > 0) {
            $prix = $montant / $litres;
            if (abs($prix - (float) $prixHabituel) > (float) $prixHabituel * self::SEUIL_PRIX) {
                $anomalies[] = 'Prix au litre de '.round($prix).' : habituellement '.round((float) $prixHabituel).' pour ce carburant.';
            }
        }
        if (in_array($v->statut, ['IMMOBILISE', 'EN_ENTRETIEN'], true)) {
            $anomalies[] = 'Plein d\'un véhicule '.mb_strtolower(Flotte::STATUTS[$v->statut]).'.';
        }

        return $anomalies;
    }

    /** Consommation moyenne (L/100 km) sur les 5 derniers pleins non suspects. */
    public static function moyenne(string $vehiculeId): ?float
    {
        $valeurs = DB::table('parc.pleins')->where('vehicule_id', $vehiculeId)->where('annule', false)
            ->whereNotNull('consommation')->whereNull('anomalies')
            ->orderByDesc('kilometrage')->limit(5)->pluck('consommation');

        return $valeurs->isEmpty() ? null : round($valeurs->avg(), 2);
    }

    public function annuler(Connecte $c, string $id, string $motif): array
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $p = DB::table('parc.pleins as p')->join('parc.vehicules as v', 'v.id', '=', 'p.vehicule_id')->where('p.id', $id)
                ->lockForUpdate()->first(['p.id', 'p.annule', 'p.vehicule_id', 'v.site_id']) ?? throw ErreurMetier::introuvable('Plein introuvable.');
            Flotte::siteVisible($c, 'parc.missions.saisir', $p->site_id);
            if ($p->annule) {
                throw ErreurMetier::regle('DEJA_ANNULE', 'Ce plein est déjà annulé.');
            }
            DB::table('parc.pleins')->where('id', $id)->update(['annule' => true, 'motif_annulation' => $motif]);
            $this->journal->ecrire($c->id(), 'ANNULATION_PLEIN', 'vehicule', $p->vehicule_id, apres: ['plein' => $id, 'motif' => $motif]);

            return self::sortie(self::requete()->where('p.id', $id)->first());
        });
    }

    public static function requete(): Builder
    {
        return DB::table('parc.pleins as p')
            ->join('parc.vehicules as v', 'v.id', '=', 'p.vehicule_id')
            ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 'p.chauffeur_id')
            ->select('p.*', 'v.immatriculation', 'v.site_id', 'ch.nom as chauffeur');
    }

    /** ?site_id=&vehicule_id=&suspects=1&du=&au= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'parc.consulter', 'v.site_id');
        if ($v = $f['site_id'] ?? null) {
            $q->where('v.site_id', $v);
        }
        if ($v = $f['vehicule_id'] ?? null) {
            $q->where('p.vehicule_id', $v);
        }
        if ($f['suspects'] ?? false) {
            $q->whereNotNull('p.anomalies')->where('p.annule', false);
        }
        if ($du = $f['du'] ?? null) {
            $q->where('p.date_plein', '>=', $du);
        }
        if ($au = $f['au'] ?? null) {
            $q->where('p.date_plein', '<=', $au);
        }

        return $q->orderByDesc('p.date_plein')->orderByDesc('p.kilometrage');
    }

    public static function sortie(object $p): array
    {
        return [
            'id' => $p->id, 'vehicule_id' => $p->vehicule_id, 'immatriculation' => $p->immatriculation, 'chauffeur' => $p->chauffeur,
            'date_plein' => substr($p->date_plein, 0, 10), 'kilometrage' => (int) $p->kilometrage, 'litres' => (float) $p->litres,
            'montant' => (float) $p->montant, 'prix_litre' => round((float) $p->montant / (float) $p->litres, 2),
            'station' => $p->station, 'numero_ticket' => $p->numero_ticket, 'carte_id' => $p->carte_id ?? null,
            'consommation' => $p->consommation === null ? null : (float) $p->consommation,
            'anomalies' => $p->anomalies ? explode("\n", $p->anomalies) : [], 'suspect' => $p->anomalies !== null && ! $p->annule,
            'annule' => (bool) $p->annule, 'motif_annulation' => $p->motif_annulation,
        ];
    }
}
