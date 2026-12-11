<?php

namespace App\Modules\Organisation\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Referentiels\Services\Codes;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Organisation : directions -> départements -> services, et les demandeurs (agents) qui y travaillent.
 * Un demandeur est rattaché à sa direction, son département ou service, et à sa localité de travail.
 */
class Organisation
{
    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ arbre

    /** Directions avec leurs départements et services (pour l'écran d'organisation et les listes de choix). */
    public function arbre(bool $activesSeulement): array
    {
        $directions = DB::table('socle.directions as d')->leftJoin('socle.localites as l', 'l.id', '=', 'd.localite_id')
            ->when($activesSeulement, fn ($q) => $q->where('d.actif', true))->orderBy('d.nom')
            ->get(['d.id', 'd.code', 'd.nom', 'd.actif', 'd.localite_id', 'l.nom as localite',
                DB::raw('(select count(*) from socle.demandeurs x where x.direction_id = d.id and x.actif) as nb_demandeurs')]);
        $departements = collect($this->departements(null, $activesSeulement))->groupBy('direction_id');

        return $directions->map(function ($d) use ($departements) {
            $liste = collect($departements[$d->id] ?? []);
            $racines = $liste->whereNull('parent_id')->values();

            return [...(array) $d, 'actif' => (bool) $d->actif, 'nb_demandeurs' => (int) $d->nb_demandeurs,
                'departements' => $racines->map(fn ($dep) => [...$dep, 'services' => $liste->where('parent_id', $dep['id'])->values()->all()])->all()];
        })->all();
    }

    public function modifierDirection(Connecte $c, string $id, array $d): array
    {
        DB::table('socle.directions')->where('id', $id)->exists() || throw ErreurMetier::introuvable('Direction introuvable.');
        if (array_key_exists('localite_id', $d)) {
            self::localite($d['localite_id']);
            DB::table('socle.directions')->where('id', $id)->update(['localite_id' => $d['localite_id']]);
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'direction', $id, apres: ['localite_id' => $d['localite_id']]);
        }

        return collect($this->arbre(false))->firstWhere('id', $id);
    }

    // ------------------------------------------------------------------ départements et services

    public function departements(?string $directionId, bool $actifsSeulement): array
    {
        return DB::table('socle.departements as dp')
            ->join('socle.directions as di', 'di.id', '=', 'dp.direction_id')
            ->leftJoin('socle.departements as pa', 'pa.id', '=', 'dp.parent_id')
            ->leftJoin('socle.localites as l', 'l.id', '=', 'dp.localite_id')
            ->when($directionId, fn ($q) => $q->where('dp.direction_id', $directionId))
            ->when($actifsSeulement, fn ($q) => $q->where('dp.actif', true))
            ->orderBy('di.nom')->orderByRaw('coalesce(pa.nom, dp.nom)')->orderByRaw('dp.parent_id is not null')->orderBy('dp.nom')
            ->get(['dp.id', 'dp.direction_id', 'di.code as direction_code', 'di.nom as direction', 'dp.parent_id', 'pa.nom as parent',
                'dp.code', 'dp.nom', 'dp.localite_id', 'l.nom as localite', 'dp.actif',
                DB::raw('(select count(*) from socle.demandeurs x where x.departement_id = dp.id and x.actif) as nb_demandeurs')])
            ->map(fn ($x) => [...(array) $x, 'actif' => (bool) $x->actif, 'nb_demandeurs' => (int) $x->nb_demandeurs,
                'libelle' => $x->parent ? "{$x->parent} › {$x->nom}" : $x->nom])->all();
    }

    public function creerDepartement(Connecte $c, array $d): array
    {
        $direction = DB::table('socle.directions')->where('id', $d['direction_id'])->first()
            ?? throw ErreurMetier::introuvable('Direction introuvable.');
        $direction->actif || throw ErreurMetier::regle('DIRECTION_INACTIVE', "La direction {$direction->code} est désactivée.");
        $parent = null;
        if ($d['parent_id'] ?? null) {
            $parent = DB::table('socle.departements')->where('id', $d['parent_id'])->first()
                ?? throw ErreurMetier::introuvable('Département introuvable.');
            if ($parent->direction_id !== $direction->id) {
                throw ErreurMetier::regle('DEPARTEMENT_AUTRE_DIRECTION', 'Ce département appartient à une autre direction.');
            }
            if ($parent->parent_id !== null) {
                throw ErreurMetier::regle('NIVEAU_MAXIMUM', 'Un service se rattache à un département, pas à un autre service.');
            }
        }
        self::localite($d['localite_id'] ?? null);
        $code = Texte::code(($d['code'] ?? '') ?: Codes::proposer('departement', $d['nom']));
        if (DB::table('socle.departements')->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le code « {$code} » est déjà pris.", 'CODE_EXISTANT');
        }
        $id = DB::table('socle.departements')->insertGetId([
            'direction_id' => $direction->id, 'parent_id' => $parent?->id, 'code' => $code, 'nom' => Texte::nettoyer($d['nom']),
            'localite_id' => $d['localite_id'] ?? $parent?->localite_id ?? $direction->localite_id,
        ], 'id');
        $this->journal->ecrire($c->id(), 'CREATION', 'departement', $id, apres: ['code' => $code, 'nom' => $d['nom'], 'direction' => $direction->code]);

        return collect($this->departements($direction->id, false))->firstWhere('id', $id);
    }

    public function modifierDepartement(Connecte $c, string $id, array $d): array
    {
        $avant = DB::table('socle.departements')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Département introuvable.');
        $maj = array_intersect_key($d, array_flip(['nom', 'localite_id', 'actif']));
        if (array_key_exists('nom', $maj)) {
            $maj['nom'] = Texte::nettoyer($maj['nom']);
        }
        if (array_key_exists('localite_id', $maj)) {
            self::localite($maj['localite_id']);
        }
        if (($maj['actif'] ?? true) === false && DB::table('socle.departements')->where('parent_id', $id)->where('actif', true)->exists()) {
            throw ErreurMetier::regle('SERVICES_ACTIFS', 'Désactivez d\'abord les services de ce département.');
        }
        DB::table('socle.departements')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'departement', $id,
            avant: array_intersect_key((array) $avant, $maj), apres: $maj);

        return collect($this->departements($avant->direction_id, false))->firstWhere('id', $id);
    }

    // ------------------------------------------------------------------ demandeurs

    /** ?direction_id=&departement_id= (avec ses services)&localite_id=&recherche=&actifs=oui|non|tous */
    public function demandeurs(array $f): Builder
    {
        $q = self::requeteDemandeurs();
        if ($v = $f['direction_id'] ?? null) {
            $q->where('x.direction_id', $v);
        }
        if ($v = $f['departement_id'] ?? null) {
            $q->where(fn ($w) => $w->where('x.departement_id', $v)->orWhere('dp.parent_id', $v));
        }
        if ($v = $f['localite_id'] ?? null) {
            $q->where('x.localite_id', $v);
        }
        $actifs = $f['actifs'] ?? 'oui';
        if ($actifs !== 'tous') {
            $q->where('x.actif', $actifs === 'oui');
        }
        if ($v = trim((string) ($f['recherche'] ?? ''))) {
            $motif = '%'.str_replace(['%', '_'], ['\%', '\_'], $v).'%';
            $q->where(fn ($w) => $w->where('x.nom', 'ilike', $motif)->orWhere('x.matricule', 'ilike', $motif)
                ->orWhere('x.fonction', 'ilike', $motif)->orWhere('dp.nom', 'ilike', $motif)->orWhere('di.code', 'ilike', $motif));
        }

        return $q->orderBy('x.nom');
    }

    public static function demandeur(object $x): array
    {
        return [
            'id' => $x->id, 'matricule' => $x->matricule, 'nom' => $x->nom, 'fonction' => $x->fonction, 'telephone' => $x->telephone,
            'email' => $x->email, 'direction_id' => $x->direction_id, 'direction_code' => $x->direction_code, 'direction' => $x->direction,
            'departement_id' => $x->departement_id, 'departement' => $x->departement,
            'departement_libelle' => $x->departement ? ($x->departement_parent ? "{$x->departement_parent} › {$x->departement}" : $x->departement) : null,
            'localite_id' => $x->localite_id, 'localite' => $x->localite, 'utilisateur_id' => $x->utilisateur_id, 'actif' => (bool) $x->actif,
        ];
    }

    public function lireDemandeur(string $id): array
    {
        $x = self::requeteDemandeurs()->where('x.id', $id)->first() ?? throw ErreurMetier::introuvable('Demandeur introuvable.');

        return self::demandeur($x);
    }

    public function creerDemandeur(Connecte $c, array $d): array
    {
        $valeurs = $this->controlerDemandeur($d, null);
        $id = DB::table('socle.demandeurs')->insertGetId($valeurs, 'id');
        $this->journal->ecrire($c->id(), 'CREATION', 'demandeur', $id, apres: ['nom' => $valeurs['nom'], 'matricule' => $valeurs['matricule']]);

        return $this->lireDemandeur($id);
    }

    public function modifierDemandeur(Connecte $c, string $id, array $d): array
    {
        $avant = DB::table('socle.demandeurs')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Demandeur introuvable.');
        $valeurs = $this->controlerDemandeur([...(array) $avant, ...$d], $id);
        $maj = array_intersect_key($valeurs, array_flip([...array_keys($d), 'localite_id', 'departement_id']));
        DB::table('socle.demandeurs')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'demandeur', $id, avant: array_intersect_key((array) $avant, $maj), apres: $maj);

        return $this->lireDemandeur($id);
    }

    /** Pour une demande de matériel : direction, département (libellé) et localité du demandeur choisi. */
    public static function pourDemande(string $demandeurId): object
    {
        $x = self::requeteDemandeurs()->where('x.id', $demandeurId)->first() ?? throw ErreurMetier::introuvable('Demandeur introuvable.');
        $x->actif || throw ErreurMetier::regle('DEMANDEUR_INACTIF', "{$x->nom} n'est plus actif.");

        return $x;
    }

    // ------------------------------------------------------------------ outils

    private function controlerDemandeur(array $d, ?string $id): array
    {
        $direction = DB::table('socle.directions')->where('id', $d['direction_id'] ?? null)->first()
            ?? throw ErreurMetier::introuvable('Direction introuvable.');
        $departement = null;
        if ($d['departement_id'] ?? null) {
            $departement = DB::table('socle.departements')->where('id', $d['departement_id'])->first()
                ?? throw ErreurMetier::introuvable('Département introuvable.');
            if ($departement->direction_id !== $direction->id) {
                throw ErreurMetier::regle('DEPARTEMENT_AUTRE_DIRECTION', 'Ce département ou service appartient à une autre direction.',
                    ['departement_id' => $departement->id]);
            }
        }
        self::localite($d['localite_id'] ?? null);
        $matricule = ($m = trim((string) ($d['matricule'] ?? ''))) === '' ? null : Texte::code($m);
        if ($matricule && DB::table('socle.demandeurs')->where('matricule', $matricule)->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw ErreurMetier::conflit("Le matricule {$matricule} est déjà utilisé.", 'MATRICULE_EXISTANT');
        }
        if (($d['utilisateur_id'] ?? null)
            && DB::table('socle.demandeurs')->where('utilisateur_id', $d['utilisateur_id'])->when($id, fn ($q) => $q->where('id', '<>', $id))->exists()) {
            throw ErreurMetier::conflit('Ce compte est déjà rattaché à un autre demandeur.', 'COMPTE_DEJA_RATTACHE');
        }

        return [
            'matricule' => $matricule, 'nom' => Texte::nettoyer($d['nom']), 'fonction' => Texte::nettoyer($d['fonction'] ?? null),
            'telephone' => Texte::nettoyer($d['telephone'] ?? null), 'email' => Texte::nettoyer($d['email'] ?? null),
            'direction_id' => $direction->id, 'departement_id' => $departement?->id,
            // Localité : celle saisie, sinon celle du département, sinon celle de la direction
            'localite_id' => ($d['localite_id'] ?? null) ?: ($departement?->localite_id ?? $direction->localite_id),
            'utilisateur_id' => $d['utilisateur_id'] ?? null, 'actif' => (bool) ($d['actif'] ?? true),
        ];
    }

    private static function requeteDemandeurs(): Builder
    {
        return DB::table('socle.demandeurs as x')
            ->join('socle.directions as di', 'di.id', '=', 'x.direction_id')
            ->leftJoin('socle.departements as dp', 'dp.id', '=', 'x.departement_id')
            ->leftJoin('socle.departements as pa', 'pa.id', '=', 'dp.parent_id')
            ->leftJoin('socle.localites as l', 'l.id', '=', 'x.localite_id')
            ->select('x.*', 'di.code as direction_code', 'di.nom as direction', 'dp.nom as departement', 'pa.nom as departement_parent',
                'l.nom as localite');
    }

    private static function localite(?string $id): void
    {
        if ($id !== null && ! DB::table('socle.localites')->where('id', $id)->exists()) {
            throw ErreurMetier::introuvable('Localité introuvable.');
        }
    }
}
