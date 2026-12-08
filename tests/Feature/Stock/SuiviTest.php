<?php

namespace Tests\Feature\Stock;

use App\Commun\Dates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Numéros de série (un appareil = un numéro, suivi de bout en bout) et lots (péremption, premier périmé premier sorti). */
class SuiviTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    private function articleSerie(): \App\Modules\Catalogue\Models\Article
    {
        return $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
    }

    private function articleLot(bool $perissable = true): \App\Modules\Catalogue\Models\Article
    {
        return $this->article('U', ['mode_suivi' => 'LOT', 'perissable' => $perissable]);
    }

    private function statut(string $numero): string
    {
        return $this->getJson('/v1/stock/series?recherche='.$numero, $this->mag)->json('elements.0.statut');
    }

    public function test_series_a_l_entree_et_a_la_sortie(): void
    {
        $a = $this->articleSerie();
        $n = $this->code('SN');
        $ligne = fn (array $series, int $q) => [['article_id' => $a->id, 'quantite' => $q, 'series' => $series]];

        $this->entree($ligne(["{$n}1", "{$n}2"], 3))->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_NOMBRE');
        $this->entree($ligne(["{$n}1", "{$n}1"], 2))->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_EN_DOUBLE');
        $bon = $this->entree($ligne(["{$n}1", strtolower(" {$n}2 "), "{$n}3"], 3))->assertCreated()->json();
        $this->assertSame(["{$n}1", "{$n}2", "{$n}3"], $bon['lignes'][0]['series']);        // majuscules, sans espaces
        $this->assertSame('EN_STOCK', $this->statut("{$n}2"));
        $this->entree($ligne(["{$n}3"], 1))->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_DEJA_EN_STOCK');

        $this->sortie($ligne(["{$n}9"], 1))->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_INCONNUE');
        $this->sortie($ligne(["{$n}2"], 1), ['beneficiaire' => 'Site radio Mfilou'])->assertCreated();
        $this->assertSame('SORTI', $this->statut("{$n}2"));
        $this->sortie($ligne(["{$n}2"], 1))->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_ABSENTE');
        $this->assertEquals(2, $this->enStock($a));
        $this->assertSame(["{$n}1", "{$n}3"], $this->getJson("/v1/stock/articles/{$a->id}/emplacements?site_id={$this->site->id}", $this->mag)
            ->json('0.series'));

        // Historique complet de l'appareil
        $trace = $this->getJson("/v1/stock/series/trace/{$n}2", $this->mag)->assertOk()->json('0');
        $this->assertSame([['BE', 1], ['BS', -1]], array_map(fn ($e) => [$e['type_piece'], $e['sens']], $trace['historique']));
        $this->assertSame('Site radio Mfilou', $trace['historique'][1]['tiers']);

        // Un appareil sorti peut revenir (retour de chantier) : même numéro, de nouveau en stock
        $this->entree($ligne(["{$n}2"], 1), ['nature' => 'RETOUR_CHANTIER'])->assertCreated();
        $this->assertSame('EN_STOCK', $this->statut("{$n}2"));
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_annulation_avec_series(): void
    {
        $a = $this->articleSerie();
        $n = $this->code('SN');
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]])->json();
        $bs = $this->sortie([['article_id' => $a->id, 'quantite' => 1, 'series' => ["{$n}1"]]])->json();

        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Appareil non remis'], $this->mag)->assertOk();
        $this->assertSame('EN_STOCK', $this->statut("{$n}1"));
        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->assertSame('HORS_STOCK', $this->statut("{$n}1"));
        $this->assertEquals(0, $this->enStock($a));
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_lots_premier_perime_premier_sorti(): void
    {
        $a = $this->articleLot();
        $jour = Dates::aujourdhui();
        $lot = fn (string $numero, int $q, ?int $dans) => ['article_id' => $a->id, 'quantite' => $q, 'lot' => $numero,
            'date_peremption' => $dans === null ? null : $jour->copy()->addDays($dans)->toDateString()];

        $this->entree([['article_id' => $a->id, 'quantite' => 1]])->assertStatus(400)->assertJsonPath('erreur.code', 'LOT_OBLIGATOIRE');
        $this->entree([$lot('LOT-A', 1, null)])->assertStatus(400)->assertJsonPath('erreur.code', 'PEREMPTION_OBLIGATOIRE');
        $this->entree([$lot('lot-a', 5, 30), $lot('LOT-B', 5, 10)])->assertCreated();
        $this->entree([$lot('LOT-B', 1, 60)])->assertStatus(400)->assertJsonPath('erreur.code', 'PEREMPTION_DIFFERENTE');

        // 7 demandés sans préciser : les 5 du lot B (périme dans 10 jours), puis 2 du lot A
        $lignes = $this->sortie([['article_id' => $a->id, 'quantite' => 7]])->assertCreated()->json('lignes');
        $this->assertSame([['LOT-B', 5], ['LOT-A', 2]], array_map(fn ($l) => [$l['lot'], (int) $l['quantite']], $lignes));

        $this->sortie([['article_id' => $a->id, 'quantite' => 4, 'lot' => 'LOT-A']])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT');
        $this->sortie([['article_id' => $a->id, 'quantite' => 1, 'lot' => 'LOT-Z']])->assertStatus(400)->assertJsonPath('erreur.code', 'LOT_INCONNU');

        $lots = $this->getJson("/v1/stock/lots?article_id={$a->id}", $this->mag)->assertOk()->json();
        $this->assertSame([['LOT-A', 30]], array_map(fn ($l) => [$l['numero'], $l['jours_restants']], $lots));
        $this->assertSame([], $this->getJson("/v1/stock/lots?article_id={$a->id}&perimes_dans_jours=20", $this->mag)->json());
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_saisies_incoherentes_avec_le_mode_de_suivi(): void
    {
        $simple = $this->article();
        $parLot = $this->articleLot(perissable: false);
        $this->entree([['article_id' => $simple->id, 'quantite' => 1, 'lot' => 'X']])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'SUIVI_INCOHERENT');
        $this->entree([['article_id' => $parLot->id, 'quantite' => 1, 'series' => ['X1']]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'SUIVI_INCOHERENT');
        $this->entree([['article_id' => $parLot->id, 'quantite' => 1, 'lot' => 'SANS-DATE']])->assertCreated();   // non périssable
    }

    public function test_transfert_d_appareils_avec_un_manquant(): void
    {
        $a = $this->articleSerie();
        $n = $this->code('SN');
        $arrivee = $this->creerSite();
        $magArrivee = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$arrivee]);
        $this->entree([['article_id' => $a->id, 'quantite' => 3, 'series' => ["{$n}1", "{$n}2", "{$n}3"]]])->assertCreated();

        $t = $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]]], $this->mag)->assertCreated()->json();
        $this->assertSame('EN_TRANSIT', $this->statut("{$n}1"));
        $ligne = $t['lignes'][0]['id'];

        $url = "/v1/stock/transferts/{$t['id']}/reception";
        $this->postJson($url, ['lignes' => [['ligne_id' => $ligne, 'quantite_recue' => 1, 'motif_ecart' => 'Carton vide']]], $magArrivee)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_NOMBRE');
        $this->postJson($url, ['lignes' => [['ligne_id' => $ligne, 'quantite_recue' => 1, 'series_manquantes' => ["{$n}3"],
            'motif_ecart' => 'Carton vide']]], $magArrivee)->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_INCONNUE');
        $this->postJson($url, ['lignes' => [['ligne_id' => $ligne, 'quantite_recue' => 1, 'series_manquantes' => ["{$n}2"],
            'motif_ecart' => 'Carton vide à l\'arrivée']]], $magArrivee)->assertOk()->assertJsonPath('statut', 'RECU_AVEC_ECART');

        $this->assertSame('EN_STOCK', $this->statut("{$n}1"));
        $this->assertSame('PERDU', $this->getJson("/v1/stock/series?recherche={$n}2", $magArrivee)->json('elements.0.statut'));
        $this->assertSame([["{$n}1"]], array_column($this->getJson("/v1/stock/articles/{$a->id}/emplacements?site_id={$arrivee->id}",
            $magArrivee)->json(), 'series'));
    }

    public function test_deplacement_et_ajustement_d_appareils(): void
    {
        $a = $this->articleSerie();
        $n = $this->code('SN');
        $rayon = $this->emplacement('ESR');
        $this->entree([['article_id' => $a->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]])->assertCreated();

        $this->deplacement('DEPLACEMENT', [['article_id' => $a->id, 'quantite' => 1, 'series' => ["{$n}2"],
            'emplacement_depart_id' => $this->general()['id'], 'emplacement_arrivee_id' => $rayon['id']]])->assertCreated();
        $this->assertSame($rayon['code'], $this->getJson("/v1/stock/series?recherche={$n}2", $this->mag)->json('elements.0.emplacement'));

        $this->ajustement('CASSE', [['article_id' => $a->id, 'quantite' => -1, 'series' => ["{$n}2"]]], ['motif' => 'Écran brisé'])
            ->assertCreated();
        $this->assertSame('REBUT', $this->statut("{$n}2"));
        $this->assertEquals(1, $this->enStock($a));
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }
}
