<?php

namespace Tests\Support;

use App\Commun\Permissions\Registre;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\PermissionCatalogue;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Services\CatalogueDroits;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Outils communs aux tests : administrateur d'essai, comptes, sites, rôles, connexion.
 *
 * Les tests peuvent tourner sur une base qui contient déjà de vraies données : chaque test travaille dans une
 * transaction annulée à la fin (DatabaseTransactions), et tous les comptes, sites et rôles d'essai ont des noms
 * uniques, pour ne jamais toucher aux vôtres.
 */
trait OutilsSocle
{
    protected const MDP_ADMIN = 'Admin12345';

    /** Identifiant et e-mail de l'administrateur d'essai créé par preparerSocle(). */
    protected string $admin;

    protected string $emailAdmin;

    /** Catalogue des permissions (avec deux permissions « par site » d'essai) et un administrateur d'essai. */
    protected function preparerSocle(): void
    {
        Registre::declarer('Essais', [
            ['essai.stock.consulter', 'Consulter le stock (essai)'],
            ['essai.stock.saisir', 'Saisir (essai)'],
        ]);
        app(CatalogueDroits::class)->synchroniser();
        $this->admin = Str::lower($this->code('essai_admin_'));
        $this->emailAdmin = "{$this->admin}@essai.invalid";
        app(CatalogueDroits::class)->creerAdministrateur($this->admin, 'Administrateur Essai', self::MDP_ADMIN,
            $this->emailAdmin, 'Test automatique');
    }

    protected function code(string $prefixe = 'T'): string
    {
        return $prefixe.Str::upper(Str::random(6));
    }

    protected function creerUtilisateur(?string $identifiant = null, string $motDePasse = 'Secret1234', bool $provisoire = false): Utilisateur
    {
        $identifiant ??= Str::lower($this->code('essai_'));

        return Utilisateur::create([
            'identifiant' => $identifiant,
            'nom_complet' => "Agent {$identifiant}",
            'mot_de_passe' => Hash::make($motDePasse),
            'doit_changer_mdp' => $provisoire,
        ]);
    }

    protected function creerSite(?string $code = null): Site
    {
        return Site::create(['code' => $code ?? $this->code('ESS'), 'nom' => 'Site d\'essai']);
    }

    /** @param  array<int, string>  $permissions */
    protected function creerRole(array $permissions): Role
    {
        $role = Role::create(['code' => $this->code('ESSAI_'), 'nom' => 'Rôle d\'essai']);
        PermissionCatalogue::whereIn('code', $permissions)->count() === count($permissions) || $this->fail('Permission inconnue');
        $role->permissions()->sync($permissions);

        return $role;
    }

    /** @param  array<int, Site>|string  $sites  liste de sites, ou '*' pour tous les sites */
    protected function donnerRole(Utilisateur $u, Role $role, array|string $sites, ?string $debut = null, ?string $fin = null): Affectation
    {
        $a = Affectation::create([
            'utilisateur_id' => $u->id,
            'role_id' => $role->id,
            'tous_sites' => $sites === '*',
            'date_debut' => $debut ?? today()->toDateString(),
            'date_fin' => $fin,
        ]);
        if (is_array($sites)) {
            $a->sites()->sync(array_map(fn (Site $s) => $s->id, $sites));
        }

        return $a;
    }

    /** Se connecte et renvoie la réponse complète (jetons). */
    protected function connexion(string $identifiant, string $motDePasse): array
    {
        $r = $this->postJson('/v1/auth/connexion', ['identifiant' => $identifiant, 'mot_de_passe' => $motDePasse]);
        $r->assertOk();

        return $r->json();
    }

    protected function jeton(string $identifiant, string $motDePasse = 'Secret1234'): string
    {
        return $this->connexion($identifiant, $motDePasse)['jeton_acces'];
    }

    /** @return array<string, string> */
    protected function entetes(string $jeton): array
    {
        return ['Authorization' => "Bearer {$jeton}"];
    }
}
