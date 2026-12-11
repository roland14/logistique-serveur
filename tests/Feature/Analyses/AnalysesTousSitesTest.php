<?php

namespace Tests\Feature\Analyses;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Analyses sans site choisi : tous les sites que l'utilisateur voit, et seulement ceux-là. */
class AnalysesTousSitesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_vue_consolidee_sur_les_sites_visibles(): void
    {
        $this->preparerStock();
        $s2 = $this->creerSite();
        $cache = $this->creerSite();
        $analyste = $this->connecterAvec(['analyses.consulter', 'stock.seuils.gerer'], [$this->site, $s2]);
        $a = $this->article();
        $mois = now('Africa/Brazzaville')->startOfMonth()->subMonth()->toDateString();
        foreach ([[$this->site->id, 30, 1.0], [$s2->id, 10, 0.5], [$cache->id, 999, 9.0]] as [$site, $stock, $jour]) {
            DB::table('analyses.couverture')->insert(['site_id' => $site, 'article_id' => $a->id, 'stock' => $stock, 'valeur_stock' => 0,
                'consommation_jour' => $jour, 'jours_couverture' => (int) ($stock / $jour), 'derniere_sortie' => null, 'derniere_entree' => null,
                'dormant' => false]);
            DB::table('analyses.consommations_mensuelles')->insert(['site_id' => $site, 'article_id' => $a->id, 'mois' => $mois,
                'quantite' => $jour * 30, 'valeur' => 0, 'nb_sorties' => 4]);
            DB::table('analyses.seuils_recommandes')->insert(['site_id' => $site, 'article_id' => $a->id, 'minimum' => 5, 'maximum' => 20,
                'stock_securite' => 1, 'consommation_mois' => $jour * 30, 'delai_jours' => 21, 'origine_delai' => 'MESURE']);
        }

        $tdb = $this->getJson('/v1/analyses/tableau-de-bord', $analyste)->assertOk()->json();
        $this->assertSame(2, $tdb['stock']['articles']);
        $this->assertSame(8, collect($tdb['consommation_mensuelle'])->firstWhere('mois', substr($mois, 0, 7))['sorties']);

        $couv = $this->getJson('/v1/analyses/couverture', $analyste)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$this->site->code, $s2->code], array_column($couv, 'site'));

        $fiche = $this->getJson("/v1/analyses/article?article_id={$a->id}", $analyste)->assertOk()->json();
        $this->assertEquals(40, $fiche['couverture']['stock']);
        $this->assertSame(26, $fiche['couverture']['jours_couverture']);        // 40 / 1,5 par jour
        $this->assertCount(2, $fiche['par_site']);
        $this->assertEquals(45, $fiche['historique'][0]['quantite']);

        $seuils = $this->getJson('/v1/analyses/seuils-recommandes', $analyste)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$this->site->id, $s2->id], array_column($seuils, 'site_id'));
    }
}
