<?php

namespace Tests\Feature\Stock;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Clôture de période : contrôles préalables, plus aucun mouvement daté d'une période clôturée. */
class CloturesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    public function test_cloture_puis_mouvements_refuses_dans_la_periode(): void
    {
        $a = $this->article();
        $hier = Dates::aujourdhui()->subDay()->toDateString();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]], ['date_piece' => $hier])->assertCreated();

        $controles = $this->getJson('/v1/stock/clotures/controles?date='.Dates::aujourdhui()->toDateString(), $this->mag)->assertOk()->json();
        $this->assertContains('La date de clôture doit être passée.', $controles['bloquants']);

        // Le site d'essai a du stock sans inventaire complet validé : clôture refusée sans « forcer »
        $avertissements = $this->getJson("/v1/stock/clotures/controles?date={$hier}", $this->mag)->json('avertissements');
        $this->assertNotEmpty(array_filter($avertissements, fn ($m) => str_contains($m, $this->site->code)));
        $this->postJson('/v1/stock/clotures', ['date_cloture' => $hier], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CLOTURE_IMPOSSIBLE');

        $cloture = $this->postJson('/v1/stock/clotures', ['date_cloture' => $hier, 'motif' => 'Clôture mensuelle', 'forcer' => true],
            $this->mag)->assertCreated()->json();
        $this->assertSame($hier, $cloture['date_cloture']);
        $this->assertNotEmpty($cloture['controles_forces']);

        // Plus rien n'est daté d'hier ; aujourd'hui reste ouvert
        $this->entree([['article_id' => $a->id, 'quantite' => 1]], ['date_piece' => $hier])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'PERIODE_CLOTUREE');
        $this->sortie([['article_id' => $a->id, 'quantite' => 2]])->assertCreated();
        $this->postJson('/v1/stock/clotures', ['date_cloture' => $hier, 'forcer' => true], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CLOTURE_IMPOSSIBLE');

        try {
            DB::transaction(fn () => DB::table('stock.clotures')->where('id', $cloture['id'])->delete());
            $this->fail('Une clôture ne doit pas pouvoir être effacée.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_cloture_reservee(): void
    {
        $magasinier = $this->connecterAvec(['stock.consulter', 'stock.entree.saisir'], [$this->site]);
        $this->getJson('/v1/stock/clotures', $magasinier)->assertForbidden();
        $this->postJson('/v1/stock/clotures', ['date_cloture' => '2020-01-31', 'forcer' => true], $magasinier)->assertForbidden();
    }
}
