<?php

namespace Tests\Feature\Socle;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Services\CatalogueDroits;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\TestCase;

/** Module Socle : installation, création d'un administrateur, rôles standards. */
class InstallationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();                           // au moins un compte existe désormais
    }

    public function test_l_installation_est_refusee_quand_des_comptes_existent(): void
    {
        $this->artisan('socle:installer', ['--identifiant' => 'intrus_essai', '--nom' => 'Intrus', '--mot-de-passe' => 'Motdepasse2026'])
            ->assertFailed();
        $this->assertFalse(Utilisateur::where('identifiant', 'intrus_essai')->exists());
    }

    public function test_un_administrateur_recoit_le_role_admin_sur_tous_les_sites(): void
    {
        $u = Utilisateur::where('identifiant', $this->admin)->firstOrFail();
        $this->assertFalse($u->doit_changer_mdp);
        $affectation = $u->affectations()->with('role')->firstOrFail();
        $this->assertSame('ADMIN', $affectation->role->code);
        $this->assertTrue($affectation->tous_sites);

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $this->assertTrue($role->systeme);
        $this->assertContains('admin.affectations.gerer', $role->codesPermissions());
        $this->assertNotContains('essai.stock.saisir', $role->codesPermissions());   // pas de droits de saisie
    }

    public function test_mot_de_passe_trop_faible_refuse(): void
    {
        try {
            app(CatalogueDroits::class)->creerAdministrateur('faible_essai', 'Faible', 'court', null, 'Test');
            $this->fail('Le mot de passe trop faible aurait dû être refusé.');
        } catch (ErreurMetier $e) {
            $this->assertSame('MOT_DE_PASSE_FAIBLE', $e->codeErreur);
        }
        $this->assertFalse(Utilisateur::where('identifiant', 'faible_essai')->exists());
    }

    public function test_roles_standards_et_permission_retiree_jamais_remise(): void
    {
        $this->artisan('socle:permissions')->assertSuccessful();
        $codes = Role::pluck('code')->all();
        foreach (['ADMIN', 'RESP_LOG', 'CHEF_MAG', 'MAGASINIER', 'AUDITEUR'] as $code) {
            $this->assertContains($code, $codes);
        }

        $auditeur = Role::where('code', 'AUDITEUR')->firstOrFail();
        $auditeur->permissions()->detach();                  // l'administrateur retire ses permissions
        app(CatalogueDroits::class)->synchroniser();         // un redémarrage ne les remet pas
        $this->assertSame([], $auditeur->fresh()->codesPermissions());
    }
}
