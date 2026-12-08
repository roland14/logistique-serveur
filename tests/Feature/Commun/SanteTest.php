<?php

namespace Tests\Feature\Commun;

use Tests\TestCase;

/** Socle technique : état du serveur et format d'erreur unique. */
class SanteTest extends TestCase
{
    public function test_le_serveur_repond_et_la_base_est_joignable(): void
    {
        $this->getJson('/sante')
            ->assertOk()
            ->assertJsonPath('statut', 'ok')
            ->assertJsonPath('base', 'ok')
            ->assertJsonPath('environnement', 'testing')
            ->assertHeader('X-Requete-Id');
    }

    public function test_une_adresse_inconnue_repond_au_format_d_erreur_unique(): void
    {
        $reponse = $this->get('/v1/n-existe-pas');

        $reponse->assertNotFound()
            ->assertJsonPath('erreur.code', 'NON_TROUVE')
            ->assertJsonStructure(['erreur' => ['code', 'message', 'details', 'requete_id']]);
        $this->assertSame($reponse->headers->get('X-Requete-Id'), $reponse->json('erreur.requete_id'));
    }

    public function test_l_identifiant_de_requete_fourni_est_repris(): void
    {
        $this->getJson('/sante', ['X-Requete-Id' => 'essai-12345678'])
            ->assertHeader('X-Requete-Id', 'essai-12345678');
    }
}
