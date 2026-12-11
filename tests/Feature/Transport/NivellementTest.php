<?php

namespace Tests\Feature\Transport;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Nivellement : transfert entre magasins et son transport créés ensemble ; séparé des livraisons (chantier, client). */
class NivellementTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_nivellement_cree_le_transfert_et_le_transport(): void
    {
        $this->preparerStock();
        $arrivee = $this->creerSite();
        $logistique = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'transport.consulter', 'transport.gerer'], [$this->site, $arrivee]);
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 50]])->assertCreated();

        $n = $this->postJson('/v1/transport/nivellements', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'nb_colis' => 3, 'lignes' => [['article_id' => $a->id, 'quantite' => 20]]], $logistique)->assertCreated()->json();
        $this->assertSame(['SITE', $arrivee->id, 'PREPAREE', 3], [$n['type_destination'], $n['site_destination_id'], $n['statut'], $n['nb_colis']]);
        $this->assertCount(1, $n['bons']);
        $this->assertSame(['BT', $n['transfert_id'], 'EN_TRANSIT'], [$n['bons'][0]['type_piece'], $n['bons'][0]['transfert_id'], $n['bons'][0]['statut_transfert']]);
        $this->assertEquals(30, $this->enStock($a));

        // Les nivellements et les livraisons sont listés à part
        $niv = $this->getJson('/v1/transport/expeditions?type=nivellement', $logistique)->assertOk()->json('elements');
        $this->assertContains($n['id'], array_column($niv, 'id'));
        $liv = $this->getJson('/v1/transport/expeditions?type=livraison', $logistique)->assertOk()->json('elements');
        $this->assertNotContains($n['id'], array_column($liv, 'id'));

        // Sans le droit transport : rien n'est créé (ni transfert, ni transport)
        $magasin = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$this->site, $arrivee]);
        $avant = DB::table('stock.transferts')->count();
        $this->postJson('/v1/transport/nivellements', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $magasin)->assertForbidden();
        $this->assertSame($avant, DB::table('stock.transferts')->count());

        // Stock insuffisant : tout est annulé
        $this->postJson('/v1/transport/nivellements', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 999]]], $logistique)->assertStatus(400);
        $this->assertSame($avant, DB::table('stock.transferts')->count());
    }
}
