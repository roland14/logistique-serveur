<?php

namespace Tests\Feature\Socle;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\Support\OutilsSocle;
use Tests\TestCase;

/** Module Socle : connexion, mot de passe provisoire, verrouillage, sessions. */
class ConnexionTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();
        // Route d'essai réservée aux comptes prêts à travailler (mot de passe provisoire déjà changé)
        Route::middleware('connecte')->get('/v1/_essai', fn () => ['ok' => true]);
    }

    public function test_connexion_par_identifiant_ou_par_email(): void
    {
        foreach ([$this->admin, strtoupper($this->admin), $this->emailAdmin] as $identifiant) {
            $this->postJson('/v1/auth/connexion', ['identifiant' => $identifiant, 'mot_de_passe' => self::MDP_ADMIN])
                ->assertOk()
                ->assertJsonPath('type_jeton', 'Bearer')
                ->assertJsonPath('doit_changer_mdp', false)
                ->assertJsonStructure(['jeton_acces', 'jeton_renouvellement', 'expire_dans']);
        }
    }

    public function test_le_message_d_echec_ne_revele_pas_si_le_compte_existe(): void
    {
        $r1 = $this->postJson('/v1/auth/connexion', ['identifiant' => $this->admin, 'mot_de_passe' => 'mauvais']);
        $r2 = $this->postJson('/v1/auth/connexion', ['identifiant' => 'personne_inconnue_xyz', 'mot_de_passe' => 'mauvais']);

        $r1->assertUnauthorized();
        $r2->assertUnauthorized();
        $this->assertSame($r1->json('erreur.message'), $r2->json('erreur.message'));
    }

    public function test_champs_obligatoires(): void
    {
        $this->postJson('/v1/auth/connexion', [])
            ->assertStatus(422)
            ->assertJsonPath('erreur.code', 'DONNEES_INVALIDES');
    }

    public function test_acces_refuse_sans_jeton_ou_avec_un_faux_jeton(): void
    {
        $this->getJson('/v1/moi')->assertUnauthorized()->assertJsonPath('erreur.code', 'NON_AUTHENTIFIE');
        $this->getJson('/v1/moi', $this->entetes('faux-jeton'))->assertUnauthorized()->assertJsonPath('erreur.code', 'JETON_INVALIDE');
    }

    public function test_un_mot_de_passe_provisoire_doit_etre_change(): void
    {
        $u = $this->creerUtilisateur(null, 'Provisoire1', provisoire: true);
        $jeton = $this->jeton($u->identifiant, 'Provisoire1');

        $this->getJson('/v1/moi', $this->entetes($jeton))->assertOk();                         // le profil reste lisible
        $this->getJson('/v1/_essai', $this->entetes($jeton))
            ->assertForbidden()->assertJsonPath('erreur.code', 'MOT_DE_PASSE_A_CHANGER');       // mais pas le reste

        $this->postJson('/v1/auth/mot-de-passe', ['ancien_mot_de_passe' => 'Provisoire1', 'nouveau_mot_de_passe' => 'court'],
            $this->entetes($jeton))->assertStatus(400)->assertJsonPath('erreur.code', 'MOT_DE_PASSE_FAIBLE');

        $nouvelle = $this->postJson('/v1/auth/mot-de-passe',
            ['ancien_mot_de_passe' => 'Provisoire1', 'nouveau_mot_de_passe' => 'Definitif2026'], $this->entetes($jeton))
            ->assertOk()->assertJsonPath('doit_changer_mdp', false)->json();

        $this->getJson('/v1/_essai', $this->entetes($jeton))->assertUnauthorized();             // ancien jeton fermé
        $this->getJson('/v1/_essai', $this->entetes($nouvelle['jeton_acces']))->assertOk();
        $this->assertFalse($u->fresh()->doit_changer_mdp);
    }

    public function test_verrouillage_apres_cinq_mots_de_passe_faux(): void
    {
        $id = $this->creerUtilisateur()->identifiant;
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/connexion', ['identifiant' => $id, 'mot_de_passe' => 'faux']);
        }
        $this->postJson('/v1/auth/connexion', ['identifiant' => $id, 'mot_de_passe' => 'Secret1234'])
            ->assertUnauthorized()->assertJsonPath('erreur.code', 'COMPTE_VERROUILLE');

        $this->travel(16)->minutes();
        $this->postJson('/v1/auth/connexion', ['identifiant' => $id, 'mot_de_passe' => 'Secret1234'])->assertOk();
    }

    public function test_le_renouvellement_change_les_jetons_et_detecte_un_vol(): void
    {
        $paire = $this->connexion($this->admin, self::MDP_ADMIN);
        $nouvelle = $this->postJson('/v1/auth/renouveler', ['jeton_renouvellement' => $paire['jeton_renouvellement']])
            ->assertOk()->json();
        $this->assertNotSame($paire['jeton_renouvellement'], $nouvelle['jeton_renouvellement']);

        // L'ancien jeton est présenté à nouveau (vol probable) : toutes les sessions du compte sont fermées.
        $this->postJson('/v1/auth/renouveler', ['jeton_renouvellement' => $paire['jeton_renouvellement']])->assertUnauthorized();
        $this->postJson('/v1/auth/renouveler', ['jeton_renouvellement' => $nouvelle['jeton_renouvellement']])->assertUnauthorized();
        $this->getJson('/v1/moi', $this->entetes($nouvelle['jeton_acces']))
            ->assertUnauthorized()->assertJsonPath('erreur.code', 'SESSION_REVOQUEE');
    }

    public function test_le_jeton_d_acces_expire_mais_se_renouvelle(): void
    {
        $paire = $this->connexion($this->admin, self::MDP_ADMIN);
        $this->travel(31)->minutes();
        $this->getJson('/v1/moi', $this->entetes($paire['jeton_acces']))
            ->assertUnauthorized()->assertJsonPath('erreur.code', 'SESSION_EXPIREE');
        $nouvelle = $this->postJson('/v1/auth/renouveler', ['jeton_renouvellement' => $paire['jeton_renouvellement']])
            ->assertOk()->json();
        $this->getJson('/v1/moi', $this->entetes($nouvelle['jeton_acces']))->assertOk();
    }

    public function test_deconnexion_et_deconnexion_partout(): void
    {
        $paire = $this->connexion($this->admin, self::MDP_ADMIN);
        $this->postJson('/v1/auth/deconnexion', ['jeton_renouvellement' => $paire['jeton_renouvellement']])->assertNoContent();
        $this->getJson('/v1/moi', $this->entetes($paire['jeton_acces']))->assertUnauthorized();

        $a = $this->connexion($this->admin, self::MDP_ADMIN);
        $b = $this->connexion($this->admin, self::MDP_ADMIN);
        $this->postJson('/v1/auth/deconnexion-partout', [], $this->entetes($a['jeton_acces']))->assertNoContent();
        $this->getJson('/v1/moi', $this->entetes($b['jeton_acces']))->assertUnauthorized();
    }

    public function test_un_compte_desactive_est_deconnecte(): void
    {
        $u = $this->creerUtilisateur();
        $jeton = $this->jeton($u->identifiant);
        $u->forceFill(['actif' => false])->save();

        $this->getJson('/v1/moi', $this->entetes($jeton))->assertUnauthorized()->assertJsonPath('erreur.code', 'COMPTE_INACTIF');
        $this->postJson('/v1/auth/connexion', ['identifiant' => $u->identifiant, 'mot_de_passe' => 'Secret1234'])
            ->assertUnauthorized()->assertJsonPath('erreur.code', 'COMPTE_INACTIF');
    }

    public function test_la_connexion_est_journalisee(): void
    {
        $this->connexion($this->admin, self::MDP_ADMIN);
        $id = \App\Modules\Socle\Models\Utilisateur::where('identifiant', $this->admin)->value('id');
        $this->assertDatabaseHas('socle.journal_audit', ['action' => 'CONNEXION', 'entite' => 'utilisateur', 'entite_id' => $id]);
    }
}
