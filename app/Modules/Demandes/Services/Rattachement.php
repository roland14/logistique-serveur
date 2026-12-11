<?php

namespace App\Modules\Demandes\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Organisation\Services\Organisation;
use Illuminate\Support\Facades\DB;

/**
 * Rattachement d'une demande de matériel à l'organisation : le demandeur choisi dans la liste donne sa direction,
 * son département ou service et sa localité ; sans demandeur de la liste, on garde le nom libre (et le département
 * s'il est choisi). Le texte « demandeur » et « service » reste rempli : les anciennes demandes et les bons l'affichent.
 */
class Rattachement
{
    /** Complète $d (direction_id, demandeur, service) et rend les colonnes de rattachement à enregistrer. */
    public static function preparer(array &$d): array
    {
        $departementId = $d['departement_id'] ?? null;
        $localiteId = null;
        $demandeurId = null;
        if ($id = $d['demandeur_id'] ?? null) {
            $x = Organisation::pourDemande($id);
            if (($d['direction_id'] ?? null) && strtolower($d['direction_id']) !== $x->direction_id) {
                throw ErreurMetier::regle('DIRECTION_INCOHERENTE', "{$x->nom} appartient à la direction {$x->direction_code}.");
            }
            $demandeurId = $x->id;
            $d['direction_id'] = $x->direction_id;
            $d['demandeur'] = $x->nom;
            $departementId = $departementId ?: $x->departement_id;
            $localiteId = $x->localite_id;
        }
        if ($departementId) {
            $dep = DB::table('socle.departements as dp')->leftJoin('socle.departements as pa', 'pa.id', '=', 'dp.parent_id')
                ->where('dp.id', $departementId)->first(['dp.id', 'dp.direction_id', 'dp.nom', 'pa.nom as parent', 'dp.localite_id'])
                ?? throw ErreurMetier::introuvable('Département introuvable.');
            if ($dep->direction_id !== strtolower((string) $d['direction_id'])) {
                throw ErreurMetier::regle('DEPARTEMENT_AUTRE_DIRECTION', 'Ce département ou service appartient à une autre direction.');
            }
            $d['service'] = $dep->parent ? "{$dep->parent} › {$dep->nom}" : $dep->nom;
            $localiteId ??= $dep->localite_id;
        }

        return ['demandeur_id' => $demandeurId, 'departement_id' => $departementId, 'localite_id' => $localiteId];
    }
}
