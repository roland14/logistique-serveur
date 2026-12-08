<?php

namespace App\Modules\Socle\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Permissions\Registre;
use App\Commun\Securite\MotDePasse;
use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\PermissionCatalogue;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Models\Utilisateur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Catalogue des permissions en base, rôle Administrateur, rôles standards et premier compte. */
class CatalogueDroits
{
    public const ROLE_ADMIN = 'ADMIN';

    public function __construct(private readonly Journal $journal) {}

    /** Recopie en base les permissions des modules actifs ; retire celles qui n'existent plus. */
    public function synchroniser(): void
    {
        DB::transaction(function () {
            $declarees = Registre::permissions();
            $existantes = PermissionCatalogue::pluck('code')->all();
            $nouvelles = array_values(array_diff(array_keys($declarees), $existantes));

            foreach ($declarees as $p) {
                PermissionCatalogue::updateOrCreate(['code' => $p['code']],
                    ['module' => $p['module'], 'libelle' => $p['libelle'], 'par_site' => $p['par_site']]);
            }
            $obsoletes = array_values(array_diff($existantes, array_keys($declarees)));
            if ($obsoletes) {
                DB::table('socle.role_permissions')->whereIn('permission_code', $obsoletes)->delete();
                PermissionCatalogue::whereIn('code', $obsoletes)->delete();
            }

            $this->roleAdministrateur();
            $this->rolesStandards($nouvelles);
        });
    }

    /** Rôle livré « Administrateur » : administration et référentiels, sans permission opérationnelle (séparation des tâches). */
    private function roleAdministrateur(): Role
    {
        $role = Role::firstOrCreate(['code' => self::ROLE_ADMIN], [
            'nom' => 'Administrateur',
            'systeme' => true,
            'description' => 'Gère les comptes, les rôles, les sites et les droits. Ne saisit pas de mouvements.',
        ]);
        $voulues = array_values(array_filter(array_keys(Registre::permissions()),
            fn (string $c) => str_starts_with($c, 'admin.') || str_starts_with($c, 'referentiels.')));
        $role->permissions()->syncWithoutDetaching($voulues);

        return $role;
    }

    /** @param  array<int, string>  $nouvelles  permissions apparues lors de cette synchronisation */
    private function rolesStandards(array $nouvelles): void
    {
        foreach (Registre::rolesStandards() as $code => $r) {
            $proposees = array_values(array_filter(Registre::propositions($code), fn (string $p) => Registre::existe($p)));
            $role = Role::where('code', $code)->first();
            if ($role === null) {
                $role = Role::create(['code' => $code, 'nom' => $r['nom'], 'description' => $r['description']]);
                $aAjouter = $proposees;
            } else {
                $aAjouter = array_values(array_intersect($proposees, $nouvelles));
            }
            if ($aAjouter) {
                $role->permissions()->syncWithoutDetaching($aAjouter);
            }
        }
    }

    /** Installation : crée le premier compte, seulement s'il n'existe encore aucun utilisateur. */
    public function creerPremierAdministrateur(string $identifiant, string $nomComplet, string $motDePasse, ?string $email): Utilisateur
    {
        if (Utilisateur::exists()) {
            throw ErreurMetier::conflit('Des comptes existent déjà : créez les suivants depuis l\'écran d\'administration.', 'DEJA_INSTALLE');
        }

        return $this->creerAdministrateur($identifiant, $nomComplet, $motDePasse, $email, "Installation de l'application");
    }

    /** Crée un compte avec le rôle Administrateur sur tous les sites (installation, ou comptes d'essai des tests). */
    public function creerAdministrateur(string $identifiant, string $nomComplet, string $motDePasse, ?string $email,
                                        string $motif): Utilisateur
    {
        MotDePasse::controlerRobustesse($motDePasse);

        return DB::transaction(function () use ($identifiant, $nomComplet, $motDePasse, $email, $motif) {
            $this->synchroniser();
            $u = Utilisateur::create([
                'identifiant' => mb_strtolower(trim($identifiant)),
                'nom_complet' => trim($nomComplet),
                'email' => $email ? mb_strtolower(trim($email)) : null,
                'mot_de_passe' => Hash::make($motDePasse),
                'doit_changer_mdp' => false,
            ]);
            Affectation::create([
                'utilisateur_id' => $u->id,
                'role_id' => Role::where('code', self::ROLE_ADMIN)->value('id'),
                'tous_sites' => true,
                'date_debut' => today(),
                'motif' => $motif,
            ]);
            $this->journal->ecrire($u->id, 'INSTALLATION', 'utilisateur', $u->id, apres: ['identifiant' => $u->identifiant]);

            return $u;
        });
    }
}
