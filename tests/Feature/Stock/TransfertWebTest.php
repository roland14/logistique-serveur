<?php

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Ajouts pour l'application web : le détail d'un transfert donne l'identifiant de ses bons (fiche et PDF). */
class TransfertWebTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_le_detail_donne_les_identifiants_des_bons(): void
    {
        $this->preparerStock();
        $arrivee = $this->creerSite();
        $entetes = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$this->site, $arrivee]);
        $a = $this->article();

        // Un site hors du périmètre est quand même proposé comme destination
        $ailleurs = $this->creerSite();
        $ids = array_column($this->getJson('/v1/stock/destinations', $entetes)->assertOk()->json(), 'id');
        $this->assertContains($ailleurs->id, $ids);
        $this->getJson('/v1/stock/destinations', $this->connecterAvec(['stock.consulter'], [$this->site]))->assertForbidden();

        $this->entree([['article_id' => $a->id, 'quantite' => 10]], [], $entetes)->assertCreated();

        $t = $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 4]]], $entetes)->assertCreated()->json();
        $this->assertNotNull($t['bon_expedition_id']);
        $this->assertNull($t['bon_reception_id']);
        $bon = $this->getJson("/v1/stock/bons/{$t['bon_expedition_id']}", $entetes)->assertOk()->json();
        $this->assertSame($t['bon_expedition'], $bon['numero']);

        $recu = $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $entetes)->assertOk()->json();
        $this->assertNotNull($recu['bon_reception_id']);
        $this->getJson("/v1/stock/bons/{$recu['bon_reception_id']}", $entetes)->assertOk()->assertJsonPath('numero', $recu['bon_reception']);
    }
}
