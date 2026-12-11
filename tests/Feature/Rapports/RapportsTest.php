<?php

namespace Tests\Feature\Rapports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Reporting : rapport de consommation (listes d'articles) et synthèse nationale. */
class RapportsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_rapport_de_consommation_et_synthese(): void
    {
        $this->preparerStock();
        $gestion = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'catalogue.referentiels.gerer'], [$this->site]);
        $modem = $this->article();
        $jarr = $this->article();

        // Liste « Kit d'installation » (créée par la migration) : on y met deux articles
        $kit = DB::table('catalogue.rapports')->where('code', 'KIT_INSTALLATION')->value('id');
        $this->postJson("/v1/rapports/{$kit}/articles", ['article_ids' => [$modem->id, $jarr->id]], $gestion)->assertOk()->assertJsonPath('ajoutes', 2);
        $this->postJson("/v1/rapports/{$kit}/articles", ['article_ids' => [$modem->id]], $gestion)->assertOk()->assertJsonPath('ajoutes', 0);

        // 300 entrés, 180 consommés : moyenne 30 / mois sur 6 mois = 1 / jour ; 120 en stock = 120 jours
        $this->entree([['article_id' => $modem->id, 'quantite' => 300]], [], $gestion)->assertCreated();
        $this->sortie([['article_id' => $modem->id, 'quantite' => 180]], [], $gestion)->assertCreated();

        $r = $this->getJson("/v1/rapports/{$kit}/consommation", $gestion)->assertOk()->json();
        $l = collect($r['lignes'])->firstWhere('article_id', $modem->id);
        $this->assertEquals(120, $l['stock']);
        $this->assertEquals(120, $l['par_site'][$this->site->id]);
        $this->assertEquals(30, $l['consommation_moyenne']);
        $this->assertSame([90, 45, 135, 120], [$l['stock_minimum'], $l['stock_securite'], $l['stock_alerte'], $l['jours_restants']]);
        $this->assertSame('NECESSAIRE', $l['criticite']);                // 120 j : tient le délai (90) mais pas délai + sécurité (135)
        $this->assertSame('SANS_CONSOMMATION', collect($r['lignes'])->firstWhere('article_id', $jarr->id)['criticite']);

        // Synthèse nationale depuis le 1er janvier : SI + entrées − sorties + autres = stock final
        $s = $this->getJson('/v1/rapports/synthese', $gestion)->assertOk()->json();
        $m = collect($s['lignes'])->firstWhere('article_id', $modem->id);
        $this->assertEquals(0, $m['stock_initial']);
        $this->assertSame([300.0, 180.0, 120.0], [(float) $m['entrees'], (float) $m['sorties'], (float) $m['stock_final']]);
        $this->assertEquals($m['stock_final'], $m['stock_initial'] + $m['entrees'] - $m['sorties'] + $m['autres']);
        $this->assertNotContains($modem->id, array_column($this->getJson('/v1/rapports/synthese?criticite=URGENT', $gestion)->json('lignes'), 'article_id'));

        // Retrait d'un article ; sans le droit de gestion : pas de modification des listes
        $this->deleteJson("/v1/rapports/{$kit}/articles/{$jarr->id}", [], $gestion)->assertNoContent();
        $this->postJson("/v1/rapports/{$kit}/articles", ['article_ids' => [$jarr->id]], $this->mag)->assertForbidden();
    }
}
