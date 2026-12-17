<?php

namespace Tests\Feature\Documents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Page de connexion personnalisable : lue sans connexion, modifiée avec le droit de personnalisation. */
class PageConnexionTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function test_personnaliser_la_page_de_connexion(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec(['admin.documents.personnaliser'], [$this->site]);

        // Sans connexion : les textes par défaut
        $this->getJson('/v1/connexion/apparence')->assertOk()->assertJsonPath('titre_formulaire', 'Connexion')->assertJsonPath('logo', false);
        // Modifier : refusé sans le droit
        $this->putJson('/v1/documents/connexion', ['titre_panneau' => 'X'], $this->mag)->assertForbidden();

        $this->putJson('/v1/documents/connexion', ['titre_panneau' => 'Gestion logistique', 'couleur_1' => '#0b5cad',
            'annonce' => 'Maintenance ce soir de 22 h à 23 h.', 'annonce_niveau' => 'alerte',
            'contacts' => "Assistance : (+242) 06 611 00 00\nE-mail : logistique@exemple.cg"], $admin)->assertOk();
        $this->putJson('/v1/documents/connexion', ['couleur_2' => 'rouge'], $admin)->assertStatus(400);
        $this->post('/v1/documents/connexion/images/logo', ['image' => UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG))],
            [...$admin, 'Accept' => 'application/json'])->assertOk()->assertJsonPath('logo', true);

        $page = $this->getJson('/v1/connexion/apparence')->assertOk()->json();
        $this->assertSame('Gestion logistique', $page['titre_panneau']);
        $this->assertSame('#0B5CAD', $page['couleur_1']);
        $this->assertSame('Maintenance ce soir de 22 h à 23 h.', $page['annonce']);
        $this->assertSame('Connexion', $page['titre_formulaire']);           // pas modifié : valeur par défaut
        $this->assertStringContainsString('logistique@exemple.cg', $page['contacts']);
        $this->get('/v1/connexion/images/logo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get('/v1/connexion/images/fond')->assertNotFound();

        // Titre de la photo vidé : plus rien d'affiché ; titre du formulaire vidé : retour au texte d'origine
        $this->putJson('/v1/documents/connexion', ['titre_panneau' => '', 'sous_titre_panneau' => '', 'titre_formulaire' => ''], $admin)->assertOk()
            ->assertJsonPath('titre_panneau', '')->assertJsonPath('sous_titre_panneau', '')->assertJsonPath('titre_formulaire', 'Connexion');
    }
}
