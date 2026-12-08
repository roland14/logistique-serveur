<?php

namespace Tests\Feature\Stock;

use App\Modules\Socle\Models\Site;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Transferts entre sites : expédition (en transit), réception avec ou sans écart, annulation. */
class TransfertsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private Site $arrivee;

    /** Magasinier du site d'arrivée. */
    private array $magArrivee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->arrivee = $this->creerSite();
        $this->magArrivee = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$this->arrivee]);
    }

    private function expedier(array $lignes, array $champs = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $this->arrivee->id,
            'lignes' => $lignes, ...$champs], $this->mag);
    }

    private function stockArrivee(string $articleId): float
    {
        return (float) collect($this->getJson("/v1/stock/articles/{$articleId}/emplacements?site_id={$this->arrivee->id}", $this->magArrivee)
            ->assertOk()->json())->sum('quantite');
    }

    public function test_expedition_puis_reception_complete(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();

        $t = $this->expedier([['article_id' => $a->id, 'quantite' => 6]], ['transporteur' => 'Camion CT', 'chauffeur' => 'J. Mabiala'])
            ->assertCreated()->json();
        $this->assertSame('EN_TRANSIT', $t['statut']);
        $this->assertStringStartsWith("BT-{$this->site->code}-", $t['numero']);
        $this->assertSame($t['numero'], $t['bon_expedition']);
        $this->assertEquals(6, $t['lignes'][0]['quantite_expediee']);
        $this->assertEquals(4, $this->enStock($a));

        // En transit : visible du site d'arrivée, pas encore dans son stock
        $dispo = collect($this->getJson("/v1/stock/disponible?article_id={$a->id}", $this->magArrivee)->assertOk()->json('sites'));
        $this->assertEquals(6, $dispo->firstWhere('site_id', $this->arrivee->id)['en_transit']);
        $this->assertSame(1, $this->getJson("/v1/stock/transferts?statut=EN_TRANSIT&site_id={$this->arrivee->id}&sens=entrant",
            $this->magArrivee)->json('total'));

        $recu = $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $this->magArrivee)->assertOk()->json();
        $this->assertSame('RECU', $recu['statut']);
        $this->assertStringStartsWith("BR-{$this->arrivee->code}-", $recu['bon_reception']);
        $this->assertEquals(0, $recu['lignes'][0]['ecart']);
        $this->assertSame('GENERAL', $recu['lignes'][0]['emplacement_reception']);
        $this->assertEquals(6, $this->stockArrivee($a->id));
        $this->assertSame(['EXPEDITION', 'RECEPTION'], array_column($recu['historique'], 'action'));

        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $this->magArrivee)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'TRANSFERT_CLOS');
    }

    public function test_reception_avec_ecart_motive(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();
        $t = $this->expedier([['article_id' => $a->id, 'quantite' => 5]])->json();
        $ligne = $t['lignes'][0]['id'];

        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", ['lignes' => [['ligne_id' => $ligne, 'quantite_recue' => 4]]],
            $this->magArrivee)->assertStatus(400)->assertJsonPath('erreur.code', 'MOTIF_ECART');
        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", ['lignes' => [['ligne_id' => $ligne, 'quantite_recue' => 6]]],
            $this->magArrivee)->assertStatus(400)->assertJsonPath('erreur.code', 'RECU_SUPERIEUR');

        $recu = $this->postJson("/v1/stock/transferts/{$t['id']}/reception", ['lignes' => [
            ['ligne_id' => $ligne, 'quantite_recue' => 4, 'motif_ecart' => 'Un carton écrasé pendant le transport'],
        ]], $this->magArrivee)->assertOk()->json();
        $this->assertSame('RECU_AVEC_ECART', $recu['statut']);
        $this->assertEquals(1, $recu['lignes'][0]['ecart']);
        $this->assertSame('Un carton écrasé pendant le transport', $recu['lignes'][0]['motif_ecart']);
        $this->assertEquals(4, $this->stockArrivee($a->id));
        $this->assertEquals(0, $this->enStock($a));                   // le manquant ne revient pas au départ
    }

    public function test_annulation_avant_reception(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated();
        $t = $this->expedier([['article_id' => $a->id, 'quantite' => 3]])->json();

        // Le bon d'expédition ne s'annule pas directement : on annule le transfert
        $bt = $this->getJson("/v1/stock/bons?type_piece=BT&site_id={$this->site->id}", $this->mag)->json('elements.0');
        $this->postJson("/v1/stock/bons/{$bt['id']}/annuler", ['motif' => 'Erreur de site'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');

        $annule = $this->postJson("/v1/stock/transferts/{$t['id']}/annuler", ['motif' => 'Erreur de site'], $this->mag)->assertOk()->json();
        $this->assertSame('ANNULE', $annule['statut']);
        $this->assertEquals(3, $this->enStock($a));
        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $this->magArrivee)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'TRANSFERT_CLOS');
    }

    public function test_controles_et_perimetre(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 2]])->assertCreated();
        $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $this->site->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $this->mag)->assertStatus(400)->assertJsonPath('erreur.code', 'MEME_SITE');
        $this->expedier([['article_id' => $a->id, 'quantite' => 5]])->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT');

        $t = $this->expedier([['article_id' => $a->id, 'quantite' => 2]])->assertCreated()->json();
        // Le départ ne réceptionne pas à la place de l'arrivée ; un tiers ne voit pas le transfert
        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $this->mag)->assertForbidden();
        $tiers = $this->connecterAvec(['stock.consulter'], [$this->creerSite()]);
        $this->getJson("/v1/stock/transferts/{$t['id']}", $tiers)->assertNotFound();
        $this->getJson("/v1/stock/transferts/{$t['id']}", $this->magArrivee)->assertOk();
    }
}
