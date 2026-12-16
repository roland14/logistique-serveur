<?php

namespace Tests\Feature\Documents;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Personnalisation des documents : en-tête, couleur, logo, signatures, code QR ; appliquée aux vrais bons. */
class ReglagesDocumentsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    public function test_personnaliser_puis_imprimer(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'admin.documents.personnaliser'], [$this->site]);

        // Sans le droit : refusé
        $this->getJson('/v1/documents/reglages', $this->mag)->assertForbidden();

        $this->putJson('/v1/documents/reglages', [
            'general' => ['societe' => 'Société Essai Logistique', 'pied_2' => 'RCCM ESSAI-123', 'couleur' => '#0b5cad', 'qr' => true,
                'adresse_application' => 'https://logistique.exemple.cg'],
            'modeles' => ['bon_entree' => ['titre' => 'Bon de réception magasin', 'signatures' => ['Réceptionnaire', 'Contrôle qualité'],
                'texte_bas' => 'Marchandise reçue sous réserve de contrôle.']],
        ], $admin)->assertOk()->assertJsonPath('general.couleur', '#0B5CAD');
        $this->putJson('/v1/documents/reglages', ['general' => ['couleur' => 'bleu']], $admin)->assertStatus(400);

        $logo = UploadedFile::fake()->createWithContent('logo.png', base64_decode(self::PNG));
        $this->post('/v1/documents/reglages/logo', ['logo' => $logo], [...$admin, 'Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('logo', true);
        $faux = UploadedFile::fake()->createWithContent('logo.png', 'pas une image');
        $this->post('/v1/documents/reglages/logo', ['logo' => $faux], [...$admin, 'Accept' => 'application/json'])->assertStatus(422);

        // Aperçu et vrai bon : logo (image), titre, signatures et texte personnalisés, code QR vers la page du bon
        $apercu = $this->get('/v1/documents/reglages/apercu/bon_entree', $admin)->assertOk()->getContent();
        $this->assertStringContainsString('/Subtype /Image', $apercu);

        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated()->json();
        $pdf = $this->get("/v1/documents/bons/{$be['id']}", $admin)->assertOk()->getContent();
        $texte = self::texte($pdf);
        foreach (['Société Essai Logistique', 'Bon de réception magasin', 'Réceptionnaire', 'Contrôle qualité', 'RCCM ESSAI-123',
            'Marchandise reçue sous réserve de contrôle.'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertStringContainsString('/Subtype /Image', $pdf);

        // Retour aux valeurs par défaut : champs vides
        $this->putJson('/v1/documents/reglages', ['modeles' => ['bon_entree' => ['titre' => '', 'signatures' => [], 'texte_bas' => '']]], $admin)
            ->assertOk();
        $this->delete('/v1/documents/reglages/logo', [], $admin)->assertOk()->assertJsonPath('logo', false);
    }

    /** Le texte des pages (flux décompressés). */
    private static function texte(string $pdf): string
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m);

        return mb_convert_encoding(implode("\n", array_map(fn ($flux) => @gzuncompress($flux) ?: $flux, $m[1])), 'UTF-8', 'Windows-1252');
    }
}
