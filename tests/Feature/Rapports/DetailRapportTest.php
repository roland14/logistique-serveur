<?php

namespace Tests\Feature\Rapports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Le détail d'une case de la synthèse nationale : mêmes totaux que la synthèse. */
class DetailRapportTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_detail_des_cases(): void
    {
        $this->preparerStock();
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 20]])->assertCreated();
        $this->sortie([['article_id' => $a->id, 'quantite' => 6]], ['nature' => 'CONSOMMATION_INTERNE'])->assertCreated();
        DB::table('stock.historique_excel')->insert(['article_id' => $a->id, 'site_id' => $this->site->id,
            'date_mouvement' => now()->subMonth()->toDateString(), 'sens' => -1, 'quantite' => 4, 'consommation' => true, 'document' => 'BS094']);
        $depuis = now()->startOfYear()->toDateString();

        $synthese = collect($this->getJson("/v1/rapports/synthese?depuis={$depuis}", $this->mag)->json('lignes'))->firstWhere('article_id', $a->id);
        $detail = fn (string $quoi, array $p = []) => $this->getJson('/v1/rapports/detail?'.http_build_query(
            ['article_id' => $a->id, 'quoi' => $quoi, 'depuis' => $depuis, ...$p]), $this->mag)->assertOk()->json();

        $this->assertEquals($synthese['entrees'], $detail('entrees')['total']);
        $this->assertEquals($synthese['sorties'], $detail('sorties')['total']);
        $conso = $detail('consommation');
        $this->assertEquals(10, $conso['total']);                       // 6 (bon) + 4 (historique Excel)
        $this->assertContains('historique', array_column($conso['lignes'], 'source'));
        $stock = $detail('stock', ['site_id' => $this->site->id]);
        $this->assertEquals(14, array_sum(array_column($stock['emplacements'], 'quantite')));

        // Un site qu'on ne voit pas : introuvable
        $this->getJson('/v1/rapports/detail?'.http_build_query(['article_id' => $a->id, 'quoi' => 'stock', 'site_id' => $this->creerSite()->id]),
            $this->mag)->assertNotFound();
    }
}
