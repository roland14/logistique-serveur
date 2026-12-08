<?php

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Emplacements d'un site : GENERAL automatique, création, désactivation seulement quand ils sont vides. */
class EmplacementsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    private function url(): string
    {
        return "/v1/stock/sites/{$this->site->id}/emplacements";
    }

    public function test_general_existe_toujours_et_creation(): void
    {
        $this->assertSame(['GENERAL'], array_column($this->getJson($this->url(), $this->mag)->assertOk()->json(), 'code'));

        $code = $this->code('esr');
        $e = $this->postJson($this->url(), ['code' => " {$code} ", 'libelle' => 'Rayon A', 'ordre_prelevement' => 5], $this->mag)
            ->assertCreated()->json();
        $this->assertSame(strtoupper($code), $e['code']);
        $this->assertSame([strtoupper($code), 'GENERAL'], array_column($this->getJson($this->url(), $this->mag)->json(), 'code'));

        $this->postJson($this->url(), ['code' => $code], $this->mag)->assertStatus(409)->assertJsonPath('erreur.code', 'EMPLACEMENT_EXISTANT');
        $this->postJson($this->url(), ['code' => 'X', 'type_emplacement' => 'CAVE'], $this->mag)->assertStatus(422);
        $this->assertDatabaseHas('socle.journal_audit', ['entite' => 'emplacement', 'entite_id' => $e['id'], 'action' => 'CREATION']);
    }

    public function test_desactivation_seulement_quand_vide(): void
    {
        $general = $this->getJson($this->url(), $this->mag)->json('0');
        $this->patchJson("/v1/stock/emplacements/{$general['id']}", ['actif' => false], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'EMPLACEMENT_GENERAL');

        $e = $this->emplacement('ESR');
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 3, 'emplacement_id' => $e['id']]])->assertCreated();
        $this->patchJson("/v1/stock/emplacements/{$e['id']}", ['actif' => false], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'EMPLACEMENT_NON_VIDE');
        $this->patchJson("/v1/stock/emplacements/{$e['id']}", ['type_emplacement' => 'QUARANTAINE'], $this->mag)->assertStatus(400);
        $this->patchJson("/v1/stock/emplacements/{$e['id']}", ['code' => 'AUTRE'], $this->mag)->assertStatus(422);

        $this->sortie([['article_id' => $a->id, 'quantite' => 3, 'emplacement_id' => $e['id']]])->assertCreated();
        $this->patchJson("/v1/stock/emplacements/{$e['id']}", ['actif' => false], $this->mag)->assertOk()->assertJsonPath('actif', false);

        // Un emplacement désactivé ne reçoit plus rien
        $this->entree([['article_id' => $a->id, 'quantite' => 1, 'emplacement_id' => $e['id']]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'EMPLACEMENT_INACTIF');
    }

    public function test_emplacement_d_un_autre_site_refuse(): void
    {
        $autreSite = $this->creerSite();
        $responsable = $this->connecterAvec(self::TOUS_DROITS_STOCK, '*');
        $ailleurs = $this->postJson("/v1/stock/sites/{$autreSite->id}/emplacements", ['code' => $this->code('ESX')], $responsable)
            ->assertCreated()->json();

        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 1, 'emplacement_id' => $ailleurs['id']]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'EMPLACEMENT_INCONNU');
        $this->postJson("/v1/stock/sites/{$autreSite->id}/emplacements", ['code' => 'X'], $this->mag)
            ->assertForbidden()->assertJsonPath('erreur.code', 'SITE_NON_AUTORISE');
    }
}
