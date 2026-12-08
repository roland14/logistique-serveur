<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Chauffeur;
use App\Modules\Parc\Models\Document;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Véhicules, chauffeurs et documents du parc.
 * Statut d'un véhicule : DISPONIBLE, EN_MISSION et EN_ENTRETIEN suivent les missions et entretiens ;
 * IMMOBILISE (panne, accident, attente de pièces) et REFORME (définitif) se posent à la main.
 */
class Flotte
{
    public const STATUTS = [
        'DISPONIBLE' => 'Disponible', 'EN_MISSION' => 'En mission', 'EN_ENTRETIEN' => 'En entretien',
        'IMMOBILISE' => 'Immobilisé', 'REFORME' => 'Réformé',
    ];

    /** Documents sans lesquels un véhicule ne part pas en mission. */
    public const DOCUMENTS_OBLIGATOIRES = ['ASSURANCE' => 'assurance', 'VISITE_TECHNIQUE' => 'visite technique'];

    private const CHAMPS_VEHICULE = ['immatriculation', 'site_id', 'marque', 'modele', 'type_vehicule', 'energie', 'annee',
        'numero_chassis', 'date_mise_service', 'kilometrage', 'capacite_reservoir', 'statut', 'commentaire'];

    public function __construct(private readonly Journal $journal) {}

    public static function siteVisible(Connecte $c, string $permission, string $siteId): void
    {
        if (! $c->droits()->aSurSite($permission, $siteId)) {
            $c->droits()->aSurSite('parc.consulter', $siteId) ? $c->droits()->exigerSite($permission, $siteId)
                : throw ErreurMetier::introuvable('Introuvable dans votre périmètre.');
        }
    }

    // ------------------------------------------------------------------ véhicules
    public function vehicules(Connecte $c, array $f): Builder
    {
        $q = Vehicule::query();
        $c->droits()->filtrerSites($q, 'parc.consulter', 'site_id');
        foreach (['site_id', 'statut', 'type_vehicule'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where($champ, $v);
            }
        }
        if (! ($f['avec_reformes'] ?? false) && ($f['statut'] ?? null) !== 'REFORME') {
            $q->where('statut', '<>', 'REFORME');
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes(str_replace(' ', '', $r), '%_\\').'%';
            $q->where(fn ($w) => $w->whereRaw("replace(immatriculation, ' ', '') ilike ?", [$motif])
                ->orWhere('marque', 'ilike', $motif)->orWhere('modele', 'ilike', $motif));
        }

        return $q->orderBy('immatriculation');
    }

    public function creerVehicule(Connecte $c, array $d): Vehicule
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('parc.vehicules.gerer', $siteId);
        Site::whereKey($siteId)->exists() || throw ErreurMetier::introuvable('Site introuvable.');
        $immat = self::immatriculation($d['immatriculation']);
        if (Vehicule::where('immatriculation', $immat)->exists()) {
            throw ErreurMetier::conflit("Le véhicule {$immat} est déjà enregistré.", 'VEHICULE_EXISTANT');
        }

        return DB::transaction(function () use ($c, $d, $siteId, $immat) {
            $v = Vehicule::create([
                ...array_intersect_key($d, array_flip(['marque', 'modele', 'type_vehicule', 'energie', 'annee', 'numero_chassis',
                    'date_mise_service', 'capacite_reservoir', 'commentaire'])),
                'immatriculation' => $immat, 'site_id' => $siteId, 'kilometrage' => $d['kilometrage'] ?? 0, 'statut' => 'DISPONIBLE',
            ])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'vehicule', $v->id, apres: $v->only(self::CHAMPS_VEHICULE));

            return $v;
        });
    }

    /** Modification des caractéristiques, réaffectation à un autre site, immobilisation ou réforme. */
    public function modifierVehicule(Connecte $c, Vehicule $v, array $d): Vehicule
    {
        self::siteVisible($c, 'parc.vehicules.gerer', $v->site_id);
        if ($v->statut === 'REFORME') {
            throw ErreurMetier::regle('VEHICULE_REFORME', "Le véhicule {$v->immatriculation} est réformé : il ne se modifie plus.");
        }
        if (isset($d['site_id'])) {
            $d['site_id'] = strtolower($d['site_id']);
            $c->droits()->exigerSite('parc.vehicules.gerer', $d['site_id']);
        }
        if (isset($d['statut']) && $d['statut'] !== $v->statut) {
            if (in_array($v->statut, ['EN_MISSION', 'EN_ENTRETIEN'], true)) {
                throw ErreurMetier::regle('VEHICULE_OCCUPE', "Le véhicule {$v->immatriculation} est ".mb_strtolower(self::STATUTS[$v->statut])
                    .' : clôturez d\'abord la mission ou l\'entretien.');
            }
        }
        if (isset($d['kilometrage']) && $d['kilometrage'] < $v->kilometrage) {
            throw ErreurMetier::regle('KM_INCOHERENT', "Le kilométrage ne recule pas ({$v->kilometrage} km actuellement).");
        }
        $avant = $v->only(self::CHAMPS_VEHICULE);

        return DB::transaction(function () use ($c, $v, $d, $avant) {
            $v->fill($d)->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'vehicule', $v->id, $avant, $v->only(self::CHAMPS_VEHICULE));

            return $v;
        });
    }

    /** « tl 123 ab » -> « TL-123-AB » n'est pas imposé : on garde la forme saisie, en majuscules, espaces simples. */
    public static function immatriculation(string $saisie): string
    {
        return mb_strtoupper(Texte::nettoyer($saisie) ?? '');
    }

    public function detailVehicule(Connecte $c, Vehicule $v): array
    {
        self::siteVisible($c, 'parc.consulter', $v->site_id);
        $documents = Document::where('vehicule_id', $v->id)->orderBy('type_document')->orderByDesc('date_expiration')->get();
        $courants = $documents->groupBy('type_document')->map->first();
        $aujourdhui = Dates::aujourdhui()->toDateString();

        return [
            ...self::vehicule($v),
            'documents' => $courants->values()->map(fn ($doc) => self::document($doc, $aujourdhui))->all(),
            'documents_manquants' => array_values(array_diff_key(self::DOCUMENTS_OBLIGATOIRES, $courants->all())),
            'mission_en_cours' => DB::table('parc.missions')->where('vehicule_id', $v->id)->where('statut', 'OUVERTE')->value('numero'),
            'consommation_moyenne' => Carburant::moyenne($v->id),
            'dernier_entretien' => DB::table('parc.entretiens')->where('vehicule_id', $v->id)->where('statut', 'TERMINE')
                ->orderByDesc('date_fin')->first(['numero', 'type_entretien', 'date_fin', 'kilometrage', 'prochain_km', 'prochaine_date']),
        ];
    }

    public static function vehicule(Vehicule $v): array
    {
        return [
            ...$v->only(['id', 'immatriculation', 'site_id', 'marque', 'modele', 'type_vehicule', 'energie', 'annee', 'numero_chassis',
                'kilometrage', 'statut', 'commentaire']),
            'site' => DB::table('socle.sites')->where('id', $v->site_id)->value('code'),
            'date_mise_service' => $v->date_mise_service?->toDateString(),
            'capacite_reservoir' => $v->capacite_reservoir === null ? null : (float) $v->capacite_reservoir,
            'libelle_statut' => self::STATUTS[$v->statut],
        ];
    }

    // ------------------------------------------------------------------ documents
    public function ajouterDocument(Connecte $c, Vehicule $v, array $d): Document
    {
        self::siteVisible($c, 'parc.vehicules.gerer', $v->site_id);
        if (isset($d['date_debut'], $d['date_expiration']) && $d['date_expiration'] < $d['date_debut']) {
            throw ErreurMetier::regle('DATES_INCOHERENTES', 'La date d\'expiration précède la date de début.');
        }

        return DB::transaction(function () use ($c, $v, $d) {
            $doc = Document::create([...$d, 'vehicule_id' => $v->id, 'numero' => Texte::nettoyer($d['numero'] ?? null),
                'organisme' => Texte::nettoyer($d['organisme'] ?? null)])->refresh();
            $this->journal->ecrire($c->id(), 'DOCUMENT', 'vehicule', $v->id,
                apres: ['type' => $doc->type_document, 'numero' => $doc->numero, 'expiration' => $doc->date_expiration?->toDateString()]);

            return $doc;
        });
    }

    public static function document(Document $doc, string $aujourdhui): array
    {
        $expiration = $doc->date_expiration?->toDateString();

        return [
            'id' => $doc->id, 'type_document' => $doc->type_document, 'numero' => $doc->numero, 'organisme' => $doc->organisme,
            'date_debut' => $doc->date_debut?->toDateString(), 'date_expiration' => $expiration,
            'cout' => $doc->cout === null ? null : (float) $doc->cout,
            'valide' => $expiration === null || $expiration >= $aujourdhui,
        ];
    }

    /** Documents obligatoires manquants ou expirés à une date (libellés), pour bloquer un départ en mission. */
    public static function documentsNonValides(string $vehiculeId, string $jour): array
    {
        $problemes = [];
        foreach (self::DOCUMENTS_OBLIGATOIRES as $type => $libelle) {
            $expiration = DB::table('parc.documents')->where('vehicule_id', $vehiculeId)->where('type_document', $type)
                ->orderByRaw('date_expiration desc nulls first')->value('date_expiration');
            $existe = DB::table('parc.documents')->where('vehicule_id', $vehiculeId)->where('type_document', $type)->exists();
            if (! $existe) {
                $problemes[] = "{$libelle} manquante";
            } elseif ($expiration !== null && substr($expiration, 0, 10) < $jour) {
                $problemes[] = "{$libelle} expirée le ".date('d/m/Y', strtotime($expiration));
            }
        }

        return $problemes;
    }

    // ------------------------------------------------------------------ chauffeurs
    public function chauffeurs(Connecte $c, array $f): Builder
    {
        $q = Chauffeur::query();
        $c->droits()->filtrerSites($q, 'parc.consulter', 'site_id');
        if ($v = $f['site_id'] ?? null) {
            $q->where('site_id', $v);
        }
        if (! ($f['avec_inactifs'] ?? false)) {
            $q->where('actif', true);
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('nom', 'ilike', $motif)->orWhere('matricule', 'ilike', $motif));
        }

        return $q->orderBy('nom');
    }

    public function creerChauffeur(Connecte $c, array $d): Chauffeur
    {
        $d['site_id'] = strtolower($d['site_id']);
        $c->droits()->exigerSite('parc.vehicules.gerer', $d['site_id']);
        $d['matricule'] = Texte::code($d['matricule']);
        if (Chauffeur::where('matricule', $d['matricule'])->exists()) {
            throw ErreurMetier::conflit("Le matricule {$d['matricule']} est déjà utilisé.", 'CHAUFFEUR_EXISTANT');
        }

        return DB::transaction(function () use ($c, $d) {
            $ch = Chauffeur::create([...$d, 'nom' => Texte::nettoyer($d['nom']), 'actif' => true])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'chauffeur', $ch->id, apres: ['matricule' => $ch->matricule, 'nom' => $ch->nom]);

            return $ch;
        });
    }

    public function modifierChauffeur(Connecte $c, Chauffeur $ch, array $d): Chauffeur
    {
        self::siteVisible($c, 'parc.vehicules.gerer', $ch->site_id);
        if (isset($d['site_id'])) {
            $d['site_id'] = strtolower($d['site_id']);
            $c->droits()->exigerSite('parc.vehicules.gerer', $d['site_id']);
        }

        return DB::transaction(function () use ($c, $ch, $d) {
            $ch->fill($d)->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'chauffeur', $ch->id, apres: array_keys($d));

            return $ch;
        });
    }

    public static function chauffeur(Chauffeur $ch): array
    {
        $expiration = $ch->date_expiration_permis?->toDateString();

        return [
            ...$ch->only(['id', 'matricule', 'nom', 'telephone', 'site_id', 'numero_permis', 'categories_permis', 'actif']),
            'date_expiration_permis' => $expiration,
            'permis_valide' => $expiration === null || $expiration >= Dates::aujourdhui()->toDateString(),
        ];
    }
}
