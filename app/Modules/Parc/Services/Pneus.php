<?php

namespace App\Modules\Parc\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pneus : chaque pneu a un numéro et une vie (en stock, monté à une position d'un véhicule, démonté, réformé).
 * Les kilomètres parcourus s'accumulent à chaque démontage (compteur du véhicule au démontage - au montage) :
 * on connaît ainsi le coût au kilomètre de chaque marque. Une position ne porte qu'un pneu à la fois.
 */
class Pneus
{
    /** Avant gauche / droit, arrière gauche / droit, jumelés intérieurs (camions), roue de secours. */
    public const POSITIONS = ['AVG', 'AVD', 'ARG', 'ARD', 'ARGI', 'ARDI', 'ARGE', 'ARDE', 'SEC'];

    public function __construct(private readonly Journal $journal) {}

    public function creer(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        Flotte::siteVisible($c, 'parc.pneus.gerer', $siteId);
        $numero = Texte::code($d['numero']);
        if (DB::table('parc.pneus')->where('numero', $numero)->exists()) {
            throw ErreurMetier::conflit("Le pneu {$numero} existe déjà.", 'PNEU_EXISTANT');
        }

        $fournisseur = Cartes::fournisseur($d['fournisseur_id'] ?? null);

        return DB::transaction(function () use ($c, $d, $siteId, $numero, $fournisseur) {
            $id = (string) Str::uuid();
            DB::table('parc.pneus')->insert(['id' => $id, 'numero' => $numero, 'marque' => Texte::nettoyer($d['marque']),
                'fournisseur_id' => $fournisseur?->id,
                'dimension' => Texte::code($d['dimension']), 'site_id' => $siteId, 'date_achat' => $d['date_achat'] ?? null,
                'cout' => $d['cout'] ?? null, 'statut' => 'EN_STOCK']);
            $this->journal->ecrire($c->id(), 'CREATION', 'pneu', $id, apres: ['numero' => $numero, 'dimension' => $d['dimension']]);

            return $id;
        });
    }

    public function monter(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $p = $this->verrouiller($c, $id);
            if ($p->statut !== 'EN_STOCK') {
                throw ErreurMetier::regle('PNEU_DEJA_MONTE', "Le pneu {$p->numero} est déjà monté : démontez-le d'abord.");
            }
            $v = Vehicule::whereKey($d['vehicule_id'])->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
            if ($v->site_id !== $p->site_id) {
                throw ErreurMetier::regle('VEHICULE_AUTRE_SITE', "Le véhicule {$v->immatriculation} n'est pas sur le site du pneu.");
            }
            if ($v->statut === 'REFORME') {
                throw ErreurMetier::regle('VEHICULE_REFORME', "Le véhicule {$v->immatriculation} est réformé.");
            }
            $occupant = DB::table('parc.pneus')->where('vehicule_id', $v->id)->where('position', $d['position'])->where('statut', 'MONTE')->value('numero');
            if ($occupant) {
                throw ErreurMetier::conflit("La position {$d['position']} de {$v->immatriculation} porte déjà le pneu {$occupant}.", 'POSITION_OCCUPEE');
            }
            $km = self::kilometrage($v, $d['kilometrage'] ?? null);
            DB::table('parc.pneus')->where('id', $id)->update(['statut' => 'MONTE', 'vehicule_id' => $v->id, 'position' => $d['position'],
                'km_montage' => $km, 'modifie_le' => now()]);
            $this->mouvement($c, $id, 'MONTAGE', $v->id, $d['position'], $km, $d['profondeur_mm'] ?? null, null);
        });
    }

    public function demonter(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $p = $this->verrouiller($c, $id);
            if ($p->statut !== 'MONTE') {
                throw ErreurMetier::regle('PNEU_NON_MONTE', "Le pneu {$p->numero} n'est pas monté.");
            }
            $v = Vehicule::whereKey($p->vehicule_id)->lockForUpdate()->firstOrFail();
            $km = self::kilometrage($v, $d['kilometrage'] ?? null);
            if ($km < $p->km_montage) {
                throw ErreurMetier::regle('KM_INCOHERENT', "Le pneu a été monté à {$p->km_montage} km.");
            }
            DB::table('parc.pneus')->where('id', $id)->update(['statut' => 'EN_STOCK', 'vehicule_id' => null, 'position' => null,
                'km_montage' => null, 'km_parcourus' => $p->km_parcourus + ($km - $p->km_montage), 'modifie_le' => now()]);
            $this->mouvement($c, $id, 'DEMONTAGE', $v->id, $p->position, $km, $d['profondeur_mm'] ?? null, Texte::nettoyer($d['motif'] ?? null));
            if ($d['reformer'] ?? false) {
                $this->reformerPneu($c, $id, $d['motif'] ?? 'Usé');
            }
        });
    }

    public function reformer(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $p = $this->verrouiller($c, $id);
            if ($p->statut !== 'EN_STOCK') {
                throw ErreurMetier::regle('PNEU_MONTE', "Le pneu {$p->numero} est monté : démontez-le (avec « reformer ») d'abord.");
            }
            $this->reformerPneu($c, $id, $motif);
        });
    }

    private function reformerPneu(Connecte $c, string $id, string $motif): void
    {
        DB::table('parc.pneus')->where('id', $id)->update(['statut' => 'REFORME', 'motif_reforme' => Texte::nettoyer($motif), 'modifie_le' => now()]);
        $this->mouvement($c, $id, 'REFORME', null, null, null, null, Texte::nettoyer($motif));
    }

    private function mouvement(Connecte $c, string $pneuId, string $type, ?string $vehiculeId, ?string $position, ?int $km,
                               mixed $profondeur, ?string $motif): void
    {
        DB::table('parc.pneus_mouvements')->insert(['id' => (string) Str::uuid(), 'pneu_id' => $pneuId, 'type_mouvement' => $type,
            'vehicule_id' => $vehiculeId, 'position' => $position, 'kilometrage' => $km, 'profondeur_mm' => $profondeur, 'motif' => $motif,
            'saisi_par' => $c->id()]);
        $this->journal->ecrire($c->id(), $type, 'pneu', $pneuId, apres: ['vehicule_id' => $vehiculeId, 'position' => $position, 'km' => $km]);
    }

    /** Compteur donné (il met à jour celui du véhicule s'il est plus grand) ou compteur actuel du véhicule. */
    private static function kilometrage(Vehicule $v, ?int $km): int
    {
        if ($km === null) {
            return (int) $v->kilometrage;
        }
        if ($km < $v->kilometrage) {
            throw ErreurMetier::regle('KM_INCOHERENT', "Le compteur de {$v->immatriculation} indique déjà {$v->kilometrage} km.");
        }
        if ($km > $v->kilometrage) {
            $v->forceFill(['kilometrage' => $km])->save();
        }

        return $km;
    }

    private function verrouiller(Connecte $c, string $id): object
    {
        $p = DB::table('parc.pneus')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Pneu introuvable.');
        Flotte::siteVisible($c, 'parc.pneus.gerer', $p->site_id);
        if ($p->statut === 'REFORME') {
            throw ErreurMetier::regle('PNEU_REFORME', "Le pneu {$p->numero} est réformé.");
        }

        return $p;
    }

    // ------------------------------------------------------------------ consultation

    /** ?site_id=&vehicule_id=&statut=&dimension= */
    public function lister(Connecte $c, array $f): array
    {
        $q = DB::table('parc.pneus as p')->join('socle.sites as si', 'si.id', '=', 'p.site_id')
            ->leftJoin('parc.vehicules as v', 'v.id', '=', 'p.vehicule_id')
            ->leftJoin('achats.fournisseurs as fo', 'fo.id', '=', 'p.fournisseur_id')
            ->select('p.*', 'si.code as site', 'v.immatriculation', 'v.kilometrage as km_vehicule', 'fo.nom as fournisseur');
        $c->droits()->filtrerSites($q, 'parc.consulter', 'p.site_id');
        foreach (['site_id', 'vehicule_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("p.{$champ}", $v);
            }
        }
        if ($v = $f['dimension'] ?? null) {
            $q->where('p.dimension', Texte::code($v));
        }

        return $q->orderBy('p.statut')->orderBy('v.immatriculation')->orderBy('p.position')->orderBy('p.numero')->limit(1000)->get()
            ->map(fn ($p) => self::sortie($p))->all();
    }

    /** Pneus montés sur un véhicule, par position, et leur historique. */
    public function duVehicule(Connecte $c, string $vehiculeId): array
    {
        $v = Vehicule::find($vehiculeId) ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
        Flotte::siteVisible($c, 'parc.consulter', $v->site_id);
        $montes = $this->lister($c, ['vehicule_id' => $v->id, 'statut' => 'MONTE']);
        $historique = DB::table('parc.pneus_mouvements as m')->join('parc.pneus as p', 'p.id', '=', 'm.pneu_id')
            ->where('m.vehicule_id', $v->id)->orderByDesc('m.cree_le')->limit(100)
            ->get(['m.type_mouvement', 'p.numero', 'p.marque', 'm.position', 'm.kilometrage', 'm.profondeur_mm', 'm.motif', 'm.cree_le'])
            ->map(fn ($m) => (array) $m)->all();

        return ['vehicule_id' => $v->id, 'immatriculation' => $v->immatriculation, 'kilometrage' => (int) $v->kilometrage,
            'positions' => array_column($montes, null, 'position'), 'historique' => $historique];
    }

    public static function sortie(object $p): array
    {
        $enCours = $p->statut === 'MONTE' ? max(0, (int) $p->km_vehicule - (int) $p->km_montage) : 0;
        $total = (int) $p->km_parcourus + $enCours;

        return [
            'id' => $p->id, 'numero' => $p->numero, 'marque' => $p->marque, 'dimension' => $p->dimension, 'site' => $p->site,
            'fournisseur_id' => $p->fournisseur_id ?? null, 'fournisseur' => $p->fournisseur ?? null,
            'statut' => $p->statut, 'vehicule_id' => $p->vehicule_id, 'immatriculation' => $p->immatriculation, 'position' => $p->position,
            'km_parcourus' => $total, 'cout' => $p->cout === null ? null : (float) $p->cout,
            'cout_km' => $p->cout !== null && $total > 0 ? round((float) $p->cout / $total, 2) : null,
            'date_achat' => $p->date_achat ? substr($p->date_achat, 0, 10) : null, 'motif_reforme' => $p->motif_reforme,
        ];
    }
}
