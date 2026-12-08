<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Tableau des alertes du parc, dans le périmètre de l'utilisateur :
 *  - documents (assurance, visite technique…) expirés, manquants ou qui expirent bientôt ;
 *  - permis de conduire expirés ou qui expirent bientôt ;
 *  - entretiens dus (kilométrage ou date atteints, ou proches) ;
 *  - pleins suspects des 90 derniers jours ;
 *  - missions ouvertes depuis plus de 3 jours (retour oublié ?).
 */
class Alertes
{
    public const KM_AVANT_ENTRETIEN = 500;

    public function tableau(Connecte $c, ?string $siteId, int $jours): array
    {
        $aujourdhui = Dates::aujourdhui();
        $limite = $aujourdhui->copy()->addDays($jours)->toDateString();
        $sites = $c->droits()->sites('parc.consulter');
        $filtre = function ($q, string $colonne) use ($sites, $siteId) {
            if ($sites !== '*') {
                $q->whereIn($colonne, $sites);
            }
            if ($siteId) {
                $q->where($colonne, $siteId);
            }

            return $q;
        };
        $vehicules = $filtre(DB::table('parc.vehicules as v'), 'v.site_id')->where('v.statut', '<>', 'REFORME')
            ->orderBy('v.immatriculation')->get(['v.id', 'v.immatriculation', 'v.kilometrage']);

        $documents = [];
        foreach ($vehicules as $v) {
            foreach (Flotte::DOCUMENTS_OBLIGATOIRES as $type => $libelle) {
                $doc = DB::table('parc.documents')->where('vehicule_id', $v->id)->where('type_document', $type)
                    ->orderByRaw('date_expiration desc nulls first')->first(['numero', 'date_expiration']);
                if ($doc === null) {
                    $documents[] = ['immatriculation' => $v->immatriculation, 'document' => $libelle, 'etat' => 'MANQUANT', 'date_expiration' => null];
                } elseif ($doc->date_expiration !== null && substr($doc->date_expiration, 0, 10) <= $limite) {
                    $date = substr($doc->date_expiration, 0, 10);
                    $documents[] = ['immatriculation' => $v->immatriculation, 'document' => $libelle,
                        'etat' => $date < $aujourdhui->toDateString() ? 'EXPIRE' : 'EXPIRE_BIENTOT', 'date_expiration' => $date];
                }
            }
        }

        $permis = $filtre(DB::table('parc.chauffeurs as ch'), 'ch.site_id')->where('ch.actif', true)
            ->whereNotNull('ch.date_expiration_permis')->where('ch.date_expiration_permis', '<=', $limite)
            ->orderBy('ch.date_expiration_permis')->get(['ch.matricule', 'ch.nom', 'ch.date_expiration_permis'])
            ->map(fn ($ch) => ['matricule' => $ch->matricule, 'nom' => $ch->nom, 'date_expiration' => substr($ch->date_expiration_permis, 0, 10),
                'etat' => substr($ch->date_expiration_permis, 0, 10) < $aujourdhui->toDateString() ? 'EXPIRE' : 'EXPIRE_BIENTOT'])->all();

        $entretiens = [];
        foreach ($vehicules as $v) {
            $dernier = DB::table('parc.entretiens')->where('vehicule_id', $v->id)->where('statut', 'TERMINE')
                ->where(fn ($q) => $q->whereNotNull('prochain_km')->orWhereNotNull('prochaine_date'))
                ->orderByDesc('date_fin')->orderByDesc('numero')->first(['numero', 'prochain_km', 'prochaine_date']);
            if ($dernier === null) {
                continue;
            }
            $parKm = $dernier->prochain_km !== null && $v->kilometrage >= $dernier->prochain_km - self::KM_AVANT_ENTRETIEN;
            $parDate = $dernier->prochaine_date !== null && substr($dernier->prochaine_date, 0, 10) <= $limite;
            if ($parKm || $parDate) {
                $entretiens[] = ['immatriculation' => $v->immatriculation, 'kilometrage' => (int) $v->kilometrage,
                    'prochain_km' => $dernier->prochain_km === null ? null : (int) $dernier->prochain_km,
                    'prochaine_date' => $dernier->prochaine_date ? substr($dernier->prochaine_date, 0, 10) : null,
                    'depasse' => ($dernier->prochain_km !== null && $v->kilometrage >= $dernier->prochain_km)
                        || ($dernier->prochaine_date !== null && substr($dernier->prochaine_date, 0, 10) < $aujourdhui->toDateString())];
            }
        }

        $pleins = $filtre(Carburant::requete(), 'v.site_id')->whereNotNull('p.anomalies')->where('p.annule', false)
            ->where('p.date_plein', '>=', $aujourdhui->copy()->subDays(90)->toDateString())
            ->orderByDesc('p.date_plein')->get()->map(fn ($p) => Carburant::sortie($p))->all();

        $missions = $filtre(Missions::requete(), 'm.site_id')->where('m.statut', 'OUVERTE')
            ->where('m.depart_le', '<', now()->subDays(3))->orderBy('m.depart_le')->get()->map(fn ($m) => Missions::sortie($m))->all();

        return [
            'documents' => $documents,
            'permis' => $permis,
            'entretiens_dus' => $entretiens,
            'pleins_suspects' => $pleins,
            'missions_longues' => $missions,
            'total' => count($documents) + count($permis) + count($entretiens) + count($pleins) + count($missions),
        ];
    }
}
