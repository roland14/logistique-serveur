<?php

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Application web (tablette) : un compteur sans droit de consultation retrouve ses inventaires et les emplacements où compter. */
class InventairesWebTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_le_compteur_liste_ses_inventaires_et_voit_les_emplacements(): void
    {
        $this->preparerStock();
        $compteur = $this->connecterAvec(['stock.inventaire.compter'], [$this->site]);
        $a = $this->article();
        $rayon = $this->emplacement('EWB');
        $this->entree([['article_id' => $a->id, 'quantite' => 4, 'emplacement_id' => $rayon['id']]])->assertCreated();

        $inv = $this->postJson('/v1/stock/inventaires', ['site_id' => $this->site->id, 'type_inventaire' => 'PARTIEL',
            'emplacement_ids' => [$rayon['id']]], $this->mag)->assertCreated()->json();

        $liste = $this->getJson('/v1/stock/inventaires?statut=EN_COURS', $compteur)->assertOk()->json('elements');
        $this->assertContains($inv['id'], array_column($liste, 'id'));

        $detail = $this->getJson("/v1/stock/inventaires/{$inv['id']}", $compteur)->assertOk()->json();
        $this->assertSame([$rayon['id']], array_column($detail['emplacements'], 'id'));
        $this->assertSame($rayon['id'], $detail['lignes'][0]['emplacement_id']);
        $this->assertSame($this->site->code, $detail['site_code']);
        $this->assertArrayNotHasKey('quantite_theorique', $detail['lignes'][0]);   // toujours à l'aveugle

        // Sans droit sur le site, rien
        $autre = $this->connecterAvec(['stock.inventaire.compter'], [$this->creerSite()]);
        $this->assertNotContains($inv['id'], array_column($this->getJson('/v1/stock/inventaires', $autre)->assertOk()->json('elements'), 'id'));
    }
}
