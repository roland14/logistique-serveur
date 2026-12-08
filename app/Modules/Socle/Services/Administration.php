<?php

namespace App\Modules\Socle\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Permissions\Registre;
use App\Commun\Securite\MotDePasse;
use App\Commun\Texte;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Administration : comptes, rôles, affectations (rôle + sites). */
class Administration
{
    public const PERMISSION_ADMIN = 'admin.affectations.gerer';   // qui la détient peut toujours rétablir les droits

    private const CHAMPS_UTILISATEUR = ['identifiant', 'nom_complet', 'email', 'telephone', 'fonction', 'actif'];

    public function __construct(private readonly Journal $journal, private readonly Sessions $sessions) {}

    // ------------------------------------------------------------------ utilisateurs
    /** @return array{0: Utilisateur, 1: string}  le compte et son mot de passe provisoire */
    public function creerUtilisateur(Connecte $c, array $d): array
    {
        $identifiant = mb_strtolower(trim($d['identifiant']));
        $email = isset($d['email']) && $d['email'] !== null ? mb_strtolower(trim($d['email'])) : null;
        $this->verifierUnicite($identifiant, $email);
        $provisoire = $d['mot_de_passe_provisoire'] ?? MotDePasse::provisoire();
        MotDePasse::controlerRobustesse($provisoire);

        return DB::transaction(function () use ($c, $d, $identifiant, $email, $provisoire) {
            $u = Utilisateur::create([
                'identifiant' => $identifiant,
                'nom_complet' => Texte::nettoyer($d['nom_complet']),
                'email' => $email,
                'telephone' => Texte::nettoyer($d['telephone'] ?? null),
                'fonction' => Texte::nettoyer($d['fonction'] ?? null),
                'mot_de_passe' => Hash::make($provisoire),
                'doit_changer_mdp' => true,
                'actif' => true,
            ])->refresh();                                    // relit les valeurs par défaut de la base (dates…)
            $this->journal->ecrire($c->id(), 'CREATION', 'utilisateur', $u->id, apres: $u->only(self::CHAMPS_UTILISATEUR));

            return [$u, $provisoire];
        });
    }

    public function modifierUtilisateur(Connecte $c, Utilisateur $u, array $d): Utilisateur
    {
        $avant = $u->only(self::CHAMPS_UTILISATEUR);
        if (array_key_exists('email', $d) && $d['email'] !== null) {
            $d['email'] = mb_strtolower(trim($d['email']));
            $this->verifierUnicite(null, $d['email'], $u->id);
        }
        if (($d['actif'] ?? null) === false && $u->id === $c->id()) {
            throw ErreurMetier::regle('DESACTIVATION_SOI', 'Vous ne pouvez pas désactiver votre propre compte.');
        }
        foreach (['nom_complet', 'telephone', 'fonction'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $d[$champ] = Texte::nettoyer($d[$champ]);
            }
        }

        return DB::transaction(function () use ($c, $u, $d, $avant) {
            $u->fill(array_intersect_key($d, array_flip(['nom_complet', 'email', 'telephone', 'fonction', 'actif'])))->save();
            if (($d['actif'] ?? null) === false) {
                $this->sessions->fermerTout($u->id);          // déconnecté immédiatement
                $this->verifierResteUnAdministrateur();
            }
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'utilisateur', $u->id, $avant, $u->only(self::CHAMPS_UTILISATEUR));

            return $u;
        });
    }

    public function reinitialiserMotDePasse(Connecte $c, Utilisateur $u): string
    {
        $provisoire = MotDePasse::provisoire();
        DB::transaction(function () use ($c, $u, $provisoire) {
            $u->forceFill(['mot_de_passe' => Hash::make($provisoire), 'doit_changer_mdp' => true,
                           'echecs_connexion' => 0, 'verrouille_jusqu' => null])->save();
            $this->sessions->fermerTout($u->id);
            $this->journal->ecrire($c->id(), 'REINITIALISATION_MOT_DE_PASSE', 'utilisateur', $u->id);
        });

        return $provisoire;
    }

    public function debloquer(Connecte $c, Utilisateur $u): Utilisateur
    {
        $u->forceFill(['echecs_connexion' => 0, 'verrouille_jusqu' => null])->save();
        $this->journal->ecrire($c->id(), 'DEBLOCAGE', 'utilisateur', $u->id);

        return $u;
    }

    private function verifierUnicite(?string $identifiant, ?string $email, ?string $sauf = null): void
    {
        if ($identifiant && Utilisateur::where('identifiant', $identifiant)->when($sauf, fn ($q) => $q->where('id', '!=', $sauf))->exists()) {
            throw ErreurMetier::conflit("L'identifiant « {$identifiant} » est déjà utilisé.", 'IDENTIFIANT_PRIS');
        }
        if ($email && Utilisateur::whereRaw('lower(email) = ?', [$email])->when($sauf, fn ($q) => $q->where('id', '!=', $sauf))->exists()) {
            throw ErreurMetier::conflit("L'adresse « {$email} » est déjà utilisée par un autre compte.", 'EMAIL_PRIS');
        }
    }

    // ------------------------------------------------------------------ rôles
    /** @param  array<int, string>  $codes */
    private function verifierPermissions(array $codes): array
    {
        $inconnues = array_values(array_filter(array_unique($codes), fn (string $c) => ! Registre::existe($c)));
        if ($inconnues) {
            throw ErreurMetier::regle('PERMISSION_INCONNUE', 'Permission(s) inconnue(s) : '.implode(', ', $inconnues), $inconnues);
        }

        return array_values(array_unique($codes));
    }

    public function creerRole(Connecte $c, array $d): Role
    {
        $code = mb_strtoupper(preg_replace('/\s+/u', '_', trim($d['code'])));
        if (Role::where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le code de rôle « {$code} » existe déjà.", 'ROLE_EXISTANT');
        }
        $permissions = $this->verifierPermissions($d['permissions'] ?? []);

        return DB::transaction(function () use ($c, $d, $code, $permissions) {
            $r = Role::create(['code' => $code, 'nom' => Texte::nettoyer($d['nom']), 'description' => $d['description'] ?? null,
                               'systeme' => false])->refresh();
            $r->permissions()->sync($permissions);
            $this->journal->ecrire($c->id(), 'CREATION', 'role', $r->id, apres: ['code' => $code, 'nom' => $r->nom, 'permissions' => $permissions]);

            return $r;
        });
    }

    public function modifierRole(Connecte $c, Role $r, array $d): Role
    {
        $avant = ['nom' => $r->nom, 'description' => $r->description, 'permissions' => $r->codesPermissions()];
        $permissions = array_key_exists('permissions', $d) ? $this->verifierPermissions($d['permissions'] ?? []) : null;

        return DB::transaction(function () use ($c, $r, $d, $avant, $permissions) {
            if (array_key_exists('nom', $d)) {
                $r->nom = Texte::nettoyer($d['nom']);
            }
            if (array_key_exists('description', $d)) {
                $r->description = $d['description'];
            }
            $r->save();
            if ($permissions !== null) {
                $r->permissions()->sync($permissions);
                $this->verifierResteUnAdministrateur();
            }
            $r->load('permissions');
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'role', $r->id, $avant,
                ['nom' => $r->nom, 'description' => $r->description, 'permissions' => $r->codesPermissions()]);

            return $r;
        });
    }

    public function supprimerRole(Connecte $c, Role $r): void
    {
        if ($r->systeme) {
            throw ErreurMetier::regle('ROLE_SYSTEME', 'Ce rôle est livré avec l\'application et ne peut pas être supprimé.');
        }
        if (Affectation::where('role_id', $r->id)->exists()) {
            throw ErreurMetier::conflit("Ce rôle a déjà été attribué : il ne peut pas être supprimé (l'historique des droits doit "
                .'rester lisible). Retirez-lui ses permissions ou renommez-le.', 'ROLE_UTILISE');
        }
        DB::transaction(function () use ($c, $r) {
            $this->journal->ecrire($c->id(), 'SUPPRESSION', 'role', $r->id, ['code' => $r->code, 'nom' => $r->nom]);
            $r->permissions()->detach();
            $r->delete();
        });
    }

    // ------------------------------------------------------------------ affectations
    /** @param  array<int, string>  $ids */
    private function sitesValides(array $ids): array
    {
        $ids = array_values(array_unique($ids));
        $trouves = Site::whereIn('id', $ids)->pluck('id')->all();
        $manquants = array_values(array_diff($ids, $trouves));
        if ($manquants) {
            throw ErreurMetier::regle('SITE_INCONNU', 'Site(s) introuvable(s).', $manquants);
        }

        return $ids;
    }

    private function etat(Affectation $a): array
    {
        return ['role_id' => $a->role_id, 'tous_sites' => $a->tous_sites, 'sites' => $a->sites()->pluck('socle.sites.id')->sort()->values()->all(),
                'date_debut' => $a->date_debut?->toDateString(), 'date_fin' => $a->date_fin?->toDateString(), 'motif' => $a->motif];
    }

    public function attribuer(Connecte $c, Utilisateur $u, array $d): Affectation
    {
        $role = Role::with('permissions')->find($d['role_id']) ?? throw ErreurMetier::introuvable('Rôle introuvable.');
        $sites = $this->sitesValides($d['site_ids'] ?? []);
        $tous = (bool) ($d['tous_sites'] ?? false);
        $parSite = array_filter($role->codesPermissions(), fn (string $p) => Registre::existe($p) && Registre::parSite($p));
        if ($parSite && ! $tous && ! $sites) {
            throw ErreurMetier::regle('SITES_OBLIGATOIRES', "Le rôle « {$role->nom} » agit sur des sites : cochez au moins un site ou « tous les sites ».");
        }

        return DB::transaction(function () use ($c, $u, $d, $role, $sites, $tous) {
            $a = Affectation::create([
                'utilisateur_id' => $u->id,
                'role_id' => $role->id,
                'tous_sites' => $tous,
                'date_debut' => $d['date_debut'] ?? today()->toDateString(),
                'date_fin' => $d['date_fin'] ?? null,
                'motif' => Texte::nettoyer($d['motif'] ?? null),
                'attribuee_par' => $c->id(),
            ])->refresh();
            $a->sites()->sync($sites);
            $this->journal->ecrire($c->id(), 'ATTRIBUTION', 'affectation', $a->id, apres: ['utilisateur_id' => $u->id, ...$this->etat($a)]);

            return $a;
        });
    }

    public function modifierAffectation(Connecte $c, Affectation $a, array $d): Affectation
    {
        $avant = $this->etat($a);

        return DB::transaction(function () use ($c, $a, $d, $avant) {
            if (array_key_exists('tous_sites', $d) && $d['tous_sites']) {
                $a->tous_sites = true;
                $a->sites()->sync([]);
            }
            if (array_key_exists('site_ids', $d) && $d['site_ids'] !== null) {
                $a->tous_sites = false;
                $a->sites()->sync($this->sitesValides($d['site_ids']));
            }
            if (array_key_exists('date_fin', $d)) {
                if ($d['date_fin'] !== null && $d['date_fin'] < $a->date_debut->toDateString()) {
                    throw ErreurMetier::regle('DATES_INCOHERENTES', 'La date de fin est antérieure à la date de début.');
                }
                $a->date_fin = $d['date_fin'];
            }
            if (array_key_exists('motif', $d)) {
                $a->motif = Texte::nettoyer($d['motif']);
            }
            $a->save();
            $this->verifierResteUnAdministrateur();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'affectation', $a->id, $avant, $this->etat($a));

            return $a;
        });
    }

    /** Retirer un droit : il est clos à la veille, jamais effacé (historique des droits). */
    public function retirer(Connecte $c, Affectation $a): Affectation
    {
        $avant = $this->etat($a);

        return DB::transaction(function () use ($c, $a, $avant) {
            $a->date_fin = today()->subDay();
            if ($a->date_debut->gt($a->date_fin)) {            // attribuée aujourd'hui ou pour plus tard : jamais entrée en vigueur
                $a->date_debut = $a->date_fin;
            }
            $a->save();
            $this->verifierResteUnAdministrateur();
            $this->journal->ecrire($c->id(), 'RETRAIT', 'affectation', $a->id, $avant, $this->etat($a));

            return $a;
        });
    }

    /** Il doit toujours rester un utilisateur actif capable d'attribuer les droits ; sinon l'opération est annulée. */
    public function verifierResteUnAdministrateur(): void
    {
        $existe = Affectation::query()->enCours()
            ->whereHas('utilisateur', fn ($q) => $q->where('actif', true))
            ->whereHas('role.permissions', fn ($q) => $q->where('code', self::PERMISSION_ADMIN))
            ->exists();
        if (! $existe) {
            throw ErreurMetier::conflit('Opération refusée : il ne resterait plus aucun administrateur actif pour gérer les droits.',
                'DERNIER_ADMINISTRATEUR');
        }
    }
}
