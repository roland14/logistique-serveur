<?php

namespace Tests\Feature\Socle;

use App\Modules\Socle\Models\Affectation;
use App\Modules\Socle\Models\Role;
use App\Modules\Socle\Models\Utilisateur;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Tests\TestCase;

/** Module Socle : administration des comptes, des rôles et des droits par site, journal d'audit. */
class AdministrationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    private array $a;   // en-têtes de l'administrateur d'essai

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();
        $this->a = $this->entetes($this->jeton($this->admin, self::MDP_ADMIN));
    }

    private function nouveauCompte(): array
    {
        $id = Str::lower($this->code('essai_'));

        return $this->postJson('/v1/admin/utilisateurs', ['identifiant' => $id, 'nom_complet' => "Agent {$id}"], $this->a)
            ->assertCreated()->json();
    }

    // ------------------------------------------------------------------ comptes
    public function test_creer_un_compte_avec_mot_de_passe_provisoire(): void
    {
        $id = Str::lower($this->code('essai_'));
        $r = $this->postJson('/v1/admin/utilisateurs', ['identifiant' => strtoupper($id), 'nom_complet' => '  Jean   Mabiala ',
            'email' => "{$id}@essai.invalid"], $this->a);

        $r->assertCreated()
            ->assertJsonPath('utilisateur.identifiant', $id)
            ->assertJsonPath('utilisateur.nom_complet', 'Jean Mabiala')
            ->assertJsonPath('utilisateur.doit_changer_mdp', true);
        $this->assertSame(12, strlen($r->json('mot_de_passe_provisoire')));

        // Le provisoire permet de se connecter, mais il faut le changer avant de travailler
        $jeton = $this->jeton($id, $r->json('mot_de_passe_provisoire'));
        $this->getJson('/v1/sites', $this->entetes($jeton))->assertForbidden()->assertJsonPath('erreur.code', 'MOT_DE_PASSE_A_CHANGER');
    }

    public function test_identifiant_et_email_uniques(): void
    {
        $compte = $this->nouveauCompte();
        $id = $compte['utilisateur']['identifiant'];
        $this->postJson('/v1/admin/utilisateurs', ['identifiant' => $id, 'nom_complet' => 'Autre'], $this->a)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'IDENTIFIANT_PRIS');
        $this->postJson('/v1/admin/utilisateurs', ['identifiant' => Str::lower($this->code('essai_')), 'nom_complet' => 'Autre',
            'email' => strtoupper($this->emailAdmin)], $this->a)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'EMAIL_PRIS');
    }

    public function test_validation_en_francais(): void
    {
        $r = $this->postJson('/v1/admin/utilisateurs', ['identifiant' => 'a b', 'nom_complet' => ''], $this->a)
            ->assertStatus(422)->assertJsonPath('erreur.code', 'DONNEES_INVALIDES');
        $champs = array_column($r->json('erreur.details'), 'champ');
        $this->assertContains('identifiant', $champs);
        $this->assertContains('nom_complet', $champs);
        $this->assertStringContainsString('obligatoire', collect($r->json('erreur.details'))->firstWhere('champ', 'nom_complet')['message']);
    }

    public function test_recherche_de_comptes(): void
    {
        $compte = $this->nouveauCompte();
        $r = $this->getJson('/v1/admin/utilisateurs?recherche='.$compte['utilisateur']['identifiant'], $this->a)->assertOk();
        $this->assertSame(1, $r->json('total'));
        $this->assertSame($compte['utilisateur']['id'], $r->json('elements.0.id'));
    }

    public function test_reinitialiser_debloquer_desactiver(): void
    {
        $u = $this->creerUtilisateur();
        $jeton = $this->jeton($u->identifiant);

        $r = $this->postJson("/v1/admin/utilisateurs/{$u->id}/reinitialiser-mot-de-passe", [], $this->a)->assertOk();
        $this->getJson('/v1/moi', $this->entetes($jeton))->assertUnauthorized();             // déconnecté
        $this->jeton($u->identifiant, $r->json('mot_de_passe_provisoire'));                    // le provisoire fonctionne

        $u->forceFill(['verrouille_jusqu' => now()->addMinutes(10)])->save();
        $this->postJson("/v1/admin/utilisateurs/{$u->id}/debloquer", [], $this->a)->assertOk()->assertJsonPath('verrouille_jusqu', null);

        $jeton = $this->jeton($u->identifiant, $r->json('mot_de_passe_provisoire'));
        $this->patchJson("/v1/admin/utilisateurs/{$u->id}", ['actif' => false], $this->a)->assertOk()->assertJsonPath('actif', false);
        $this->getJson('/v1/moi', $this->entetes($jeton))->assertUnauthorized();
    }

    public function test_on_ne_desactive_pas_son_propre_compte(): void
    {
        $moi = Utilisateur::where('identifiant', $this->admin)->firstOrFail();
        $this->patchJson("/v1/admin/utilisateurs/{$moi->id}", ['actif' => false], $this->a)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DESACTIVATION_SOI');
    }

    // ------------------------------------------------------------------ rôles
    public function test_roles_creer_modifier_supprimer(): void
    {
        $code = $this->code('ESSAI_');
        $r = $this->postJson('/v1/admin/roles', ['code' => strtolower($code), 'nom' => 'Chef magasin essai',
            'permissions' => ['essai.stock.consulter']], $this->a)->assertCreated();
        $this->assertSame($code, $r->json('code'));
        $id = $r->json('id');

        $this->patchJson("/v1/admin/roles/{$id}", ['permissions' => ['n.existe.pas']], $this->a)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'PERMISSION_INCONNUE');
        $this->patchJson("/v1/admin/roles/{$id}", ['permissions' => ['essai.stock.saisir', 'essai.stock.consulter']], $this->a)
            ->assertOk()->assertJsonPath('permissions', ['essai.stock.consulter', 'essai.stock.saisir']);

        // Un rôle déjà attribué ne se supprime pas
        $u = $this->creerUtilisateur();
        $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $id, 'tous_sites' => true], $this->a)->assertCreated();
        $this->deleteJson("/v1/admin/roles/{$id}", [], $this->a)->assertStatus(409)->assertJsonPath('erreur.code', 'ROLE_UTILISE');

        $libre = $this->postJson('/v1/admin/roles', ['code' => $this->code('ESSAI_'), 'nom' => 'Temporaire'], $this->a)->json('id');
        $this->deleteJson("/v1/admin/roles/{$libre}", [], $this->a)->assertNoContent();
    }

    public function test_le_role_administrateur_ne_se_supprime_pas(): void
    {
        $admin = Role::where('code', 'ADMIN')->firstOrFail();
        $this->deleteJson("/v1/admin/roles/{$admin->id}", [], $this->a)->assertStatus(400)->assertJsonPath('erreur.code', 'ROLE_SYSTEME');
    }

    public function test_catalogue_des_permissions(): void
    {
        $catalogue = collect($this->getJson('/v1/admin/permissions', $this->a)->assertOk()->json())->keyBy('code');
        $this->assertFalse($catalogue['admin.utilisateurs.gerer']['par_site']);
        $this->assertTrue($catalogue['essai.stock.saisir']['par_site']);
    }

    // ------------------------------------------------------------------ affectations
    public function test_attribuer_des_sites_puis_tous_les_sites_puis_retirer(): void
    {
        [$s1, $s2] = [$this->creerSite(), $this->creerSite()];
        $role = $this->creerRole(['essai.stock.consulter']);
        $u = $this->creerUtilisateur();

        $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $role->id], $this->a)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'SITES_OBLIGATOIRES');
        $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $role->id, 'tous_sites' => true,
            'site_ids' => [$s1->id]], $this->a)->assertStatus(422);

        $aff = $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations",
            ['role_id' => $role->id, 'site_ids' => [$s1->id], 'motif' => 'Prise de poste'], $this->a)->assertCreated()->json();
        $this->assertTrue($aff['en_cours']);

        $r = $this->patchJson("/v1/admin/affectations/{$aff['id']}", ['site_ids' => [$s1->id, $s2->id]], $this->a)->assertOk();
        $this->assertEqualsCanonicalizing([$s1->code, $s2->code], array_column($r->json('sites'), 'code'));
        $this->patchJson("/v1/admin/affectations/{$aff['id']}", ['tous_sites' => true], $this->a)
            ->assertOk()->assertJsonPath('tous_sites', true)->assertJsonPath('sites', []);

        $this->deleteJson("/v1/admin/affectations/{$aff['id']}", [], $this->a)->assertOk()->assertJsonPath('en_cours', false);
        $historique = $this->getJson("/v1/admin/utilisateurs/{$u->id}/affectations", $this->a)->json();
        $this->assertSame([$aff['id']], array_column($historique, 'id'));                   // gardée dans l'historique
        $this->assertSame([], $this->getJson("/v1/admin/utilisateurs/{$u->id}/affectations?historique=0", $this->a)->json());
    }

    public function test_interim_avec_date_de_fin(): void
    {
        $site = $this->creerSite();
        $role = $this->creerRole(['essai.stock.saisir']);
        $u = $this->creerUtilisateur();
        $fin = today()->addWeek()->toDateString();
        $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $role->id, 'site_ids' => [$site->id],
            'date_fin' => $fin, 'motif' => 'Intérim pendant les congés'], $this->a)
            ->assertCreated()->assertJsonPath('date_fin', $fin);
        $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $role->id, 'site_ids' => [$site->id],
            'date_fin' => today()->subDay()->toDateString()], $this->a)->assertStatus(422);
    }

    public function test_il_reste_toujours_un_administrateur(): void
    {
        // Pour ce test seulement (annulé à la fin) : seul l'administrateur d'essai garde le droit d'attribuer les droits.
        $moi = Utilisateur::where('identifiant', $this->admin)->firstOrFail();
        Affectation::query()->enCours()->where('utilisateur_id', '!=', $moi->id)
            ->whereHas('role.permissions', fn ($q) => $q->where('code', 'admin.affectations.gerer'))
            ->update(['date_fin' => today()->subDay()]);

        $aff = Affectation::where('utilisateur_id', $moi->id)->firstOrFail();
        $this->deleteJson("/v1/admin/affectations/{$aff->id}", [], $this->a)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'DERNIER_ADMINISTRATEUR');

        $role = Role::where('code', 'ADMIN')->firstOrFail();
        $this->patchJson("/v1/admin/roles/{$role->id}", ['permissions' => ['admin.journal.consulter']], $this->a)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'DERNIER_ADMINISTRATEUR');

        $this->assertTrue($aff->fresh()->estEnCours());                                       // rien n'a changé
        $this->assertContains('admin.affectations.gerer', $role->fresh()->codesPermissions());
    }

    // ------------------------------------------------------------------ journal et refus
    public function test_le_journal_trace_les_droits(): void
    {
        $u = $this->creerUtilisateur();
        $role = $this->creerRole(['essai.stock.consulter']);
        $site = $this->creerSite();
        $aff = $this->postJson("/v1/admin/utilisateurs/{$u->id}/affectations", ['role_id' => $role->id, 'site_ids' => [$site->id]],
            $this->a)->json();

        $entree = $this->getJson("/v1/admin/journal?entite=affectation&entite_id={$aff['id']}", $this->a)->assertOk()->json('elements.0');
        $this->assertSame('ATTRIBUTION', $entree['action']);
        $this->assertSame('Administrateur Essai', $entree['utilisateur']);
        $this->assertSame([$site->id], $entree['apres']['sites']);
    }

    public function test_sans_droit_d_administration_403(): void
    {
        $jeton = $this->entetes($this->jeton($this->creerUtilisateur()->identifiant));
        foreach (['/v1/admin/utilisateurs', '/v1/admin/roles', '/v1/admin/journal', '/v1/admin/permissions'] as $url) {
            $this->getJson($url, $jeton)->assertForbidden()->assertJsonPath('erreur.code', 'DROIT_INSUFFISANT');
        }
        $this->postJson('/v1/sites', ['code' => 'X1', 'nom' => 'X'], $jeton)->assertForbidden();
    }

    public function test_adresse_avec_identifiant_invalide_404(): void
    {
        $this->getJson('/v1/admin/utilisateurs/pas-un-uuid', $this->a)->assertNotFound();
        $this->getJson('/v1/admin/utilisateurs/'.Str::uuid(), $this->a)->assertNotFound()->assertJsonPath('erreur.code', 'NON_TROUVE');
    }
}
