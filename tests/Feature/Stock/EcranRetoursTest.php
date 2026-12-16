<?php

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Écran « Retours en stock » : retrouver la sortie (par agent, chantier, article), puis voir le retour dans la liste. */
class EcranRetoursTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_retrouver_une_sortie_et_voir_son_retour(): void
    {
        $this->preparerStock();
        $cable = $this->article();
        $this->entree([['article_id' => $cable->id, 'quantite' => 100]])->assertCreated();
        $chantier = 'Chantier '.$this->code('');
        $bs = $this->sortie([['article_id' => $cable->id, 'quantite' => 30]], ['demandeur' => 'Paul Okemba', 'projet' => $chantier])
            ->assertCreated()->json();

        // Par chantier, par agent, par article
        foreach ([$chantier, 'okemba', $cable->reference] as $recherche) {
            $l = $this->getJson('/v1/stock/retours/sorties?recherche='.urlencode($recherche), $this->mag)->assertOk()->json();
            $this->assertContains($bs['id'], array_column($l, 'id'), $recherche);
        }

        // Tout rendu : la sortie ne figure plus parmi celles qui peuvent revenir ; le retour apparaît dans la liste
        $this->postJson("/v1/stock/bons/{$bs['id']}/retour", ['lignes' => [['article_id' => $cable->id, 'quantite' => 30]]], $this->mag)
            ->assertCreated();
        $l = $this->getJson('/v1/stock/retours/sorties?recherche='.urlencode($chantier), $this->mag)->assertOk()->json();
        $this->assertNotContains($bs['id'], array_column($l, 'id'));
        $derniers = $this->getJson("/v1/stock/retours?site_id={$this->site->id}", $this->mag)->assertOk()->json();
        $this->assertSame($bs['numero'], $derniers[0]['sortie']);
        $this->assertStringContainsString("{$cable->reference} × 30", $derniers[0]['materiel']);
    }
}
