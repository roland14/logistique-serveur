<?php

namespace Tests\Feature\Analyses;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Résultats du module d'analyse (déposés ici comme le ferait le programme Python) : lecture par site, application des seuils. */
class AnalysesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_resultats_par_site_et_application_des_seuils(): void
    {
        $this->preparerStock();
        $analyste = $this->connecterAvec(['analyses.consulter', 'stock.seuils.gerer', 'stock.consulter'], [$this->site]);
        $a = $this->article();
        $dormant = $this->article();
        $site = $this->site->id;
        $mois = now('Africa/Brazzaville')->startOfMonth();

        DB::table('analyses.executions')->insert(['id' => (string) Str::uuid(), 'debut' => now(), 'fin' => now(), 'statut' => 'REUSSIE',
            'version' => 'essai', 'bilan' => json_encode(['lignes' => []])]);
        foreach (range(1, 6) as $k) {
            DB::table('analyses.consommations_mensuelles')->insert(['site_id' => $site, 'article_id' => $a->id,
                'mois' => $mois->copy()->subMonths($k)->toDateString(), 'quantite' => 10, 'valeur' => 4500, 'nb_sorties' => 3]);
        }
        DB::table('analyses.previsions')->insert(['site_id' => $site, 'article_id' => $a->id, 'mois' => $mois->toDateString(), 'quantite' => 11,
            'methode' => 'HOLT', 'erreur_relative' => 0.05]);
        DB::table('analyses.classification')->insert([
            ['site_id' => $site, 'article_id' => $a->id, 'classe_abc' => 'A', 'classe_xyz' => 'X', 'valeur_12_mois' => 27000, 'quantite_12_mois' => 60,
                'part_cumulee' => 0.9, 'coefficient_variation' => 0.1, 'mois_avec_sortie' => 6],
            ['site_id' => $site, 'article_id' => $dormant->id, 'classe_abc' => 'C', 'classe_xyz' => 'Z', 'valeur_12_mois' => 100, 'quantite_12_mois' => 1,
                'part_cumulee' => 1, 'coefficient_variation' => null, 'mois_avec_sortie' => 1],
        ]);
        DB::table('analyses.couverture')->insert([
            ['site_id' => $site, 'article_id' => $a->id, 'stock' => 5, 'valeur_stock' => 2250, 'consommation_jour' => 0.33, 'jours_couverture' => 15,
                'derniere_sortie' => now()->toDateString(), 'derniere_entree' => null, 'dormant' => false],
            ['site_id' => $site, 'article_id' => $dormant->id, 'stock' => 40, 'valeur_stock' => 80000, 'consommation_jour' => 0, 'jours_couverture' => null,
                'derniere_sortie' => null, 'derniere_entree' => '2024-01-10', 'dormant' => true],
        ]);
        DB::table('analyses.seuils_recommandes')->insert(['site_id' => $site, 'article_id' => $a->id, 'minimum' => 9, 'maximum' => 21,
            'stock_securite' => 2, 'consommation_mois' => 10, 'delai_jours' => 21, 'origine_delai' => 'MESURE']);

        $tdb = $this->getJson("/v1/analyses/tableau-de-bord?site_id={$site}", $analyste)->assertOk()->json();
        $this->assertSame([2, 1, 1], [$tdb['stock']['articles'], $tdb['stock']['dormants'], $tdb['stock']['risque_rupture']]);
        $this->assertEquals(80000, $tdb['stock']['valeur_dormante']);
        $this->assertSame(1, $tdb['abc']['A']['articles']);
        $this->assertTrue($tdb['analyse']['a_jour']);

        $this->assertSame([$a->id], array_column($this->getJson("/v1/analyses/classification?site_id={$site}&classe_abc=A", $analyste)->json(), 'article_id'));
        $this->assertSame([$dormant->id], array_column($this->getJson("/v1/analyses/couverture?site_id={$site}&dormants=1", $analyste)->json(), 'article_id'));
        $this->assertSame([$a->id], array_column($this->getJson("/v1/analyses/couverture?site_id={$site}&rupture=1", $analyste)->json(), 'article_id'));
        $fiche = $this->getJson("/v1/analyses/article?site_id={$site}&article_id={$a->id}", $analyste)->assertOk()->json();
        $this->assertSame([6, 'HOLT'], [count($fiche['historique']), $fiche['prevision'][0]['methode']]);

        // Seuils recommandés : article sans seuil → à revoir ; appliqués → seuils réels du site
        $this->assertSame([$a->id], array_column($this->getJson("/v1/analyses/seuils-recommandes?site_id={$site}&a_revoir=1", $analyste)->json(), 'article_id'));
        $this->postJson('/v1/analyses/seuils-recommandes/appliquer', ['site_id' => $site, 'article_ids' => [$a->id]], $analyste)->assertOk();
        $seuil = DB::table('stock.seuils')->where('site_id', $site)->where('article_id', $a->id)->first();
        $this->assertEquals([9, 21], [(float) $seuil->minimum, (float) $seuil->maximum]);
        $this->postJson('/v1/analyses/seuils-recommandes/appliquer', ['site_id' => $site, 'article_ids' => [$dormant->id]], $analyste)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'SANS_RECOMMANDATION');

        // Un autre site ne voit rien
        $ailleurs = $this->connecterAvec(['analyses.consulter'], [$this->creerSite()]);
        $this->getJson("/v1/analyses/tableau-de-bord?site_id={$site}", $ailleurs)->assertNotFound();
        $this->getJson("/v1/analyses/tableau-de-bord?site_id={$site}", $this->mag)->assertForbidden();
    }
}
