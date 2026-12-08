<?php

namespace Tests\Feature\Stock;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Audit : rapport de cohérence, piste d'audit des bons, stock disponible, immuabilité garantie par la base. */
class AuditTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    public function test_rapport_de_controle_conforme_puis_ecart_detecte(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();
        $this->sortie([['article_id' => $a->id, 'quantite' => 2]])->assertCreated();

        $url = "/v1/stock/controle?site_id={$this->site->id}";
        $rapport = $this->getJson($url, $this->mag)->assertOk()->json();
        $this->assertTrue($rapport['conforme']);
        $this->assertSame(1, $rapport['soldes']['verifies']);
        $this->assertSame([], $rapport['numerotation']['trous']);

        // Un solde écrit en direct dans la base, sans mouvement : l'audit le signale
        $b = $this->article();
        DB::table('stock.stocks')->insert(['site_id' => $this->site->id, 'emplacement_id' => $this->general()['id'],
            'article_id' => $b->id, 'quantite' => '4.000']);
        $rapport = $this->getJson($url, $this->mag)->json();
        $this->assertFalse($rapport['conforme']);
        $this->assertEquals([['site' => $this->site->code, 'emplacement' => 'GENERAL', 'reference' => $b->reference,
            'lot' => null, 'solde' => 4, 'selon_mouvements' => 0]], $rapport['soldes']['ecarts']);

        $sansAudit = $this->connecterAvec(['stock.consulter'], [$this->site]);
        $this->getJson($url, $sansAudit)->assertForbidden();
    }

    public function test_transferts_en_retard_signales(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 1]], ['date_piece' => Dates::aujourdhui()->subDays(10)->toDateString()])
            ->assertCreated();
        $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $this->creerSite()->id,
            'date_expedition' => Dates::aujourdhui()->subDays(9)->toDateString(),
            'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $this->mag)->assertCreated();

        $retards = $this->getJson("/v1/stock/controle?site_id={$this->site->id}&jours_transit=7", $this->mag)->json('transferts_en_retard.liste');
        $this->assertCount(1, $retards);
        $this->assertSame(0, count($this->getJson("/v1/stock/controle?site_id={$this->site->id}&jours_transit=30", $this->mag)
            ->json('transferts_en_retard.liste')));
    }

    public function test_piste_d_audit_d_un_bon(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 2]])->json();
        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Doublon de saisie'], $this->mag)->assertOk();

        $historique = $this->getJson("/v1/stock/bons/{$be['id']}", $this->mag)->json('historique');
        $this->assertSame(['CREATION', 'ANNULATION'], array_column($historique, 'action'));
        $this->assertSame('Doublon de saisie', $historique[1]['details']['motif']);
        $this->assertNotNull($historique[0]['par']);
    }

    public function test_stock_disponible_par_site(): void
    {
        $a = $this->article();
        $q = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $this->entree([['article_id' => $a->id, 'quantite' => 7], ['article_id' => $a->id, 'quantite' => 2, 'emplacement_id' => $q['id']]])
            ->assertCreated();

        $d = $this->getJson("/v1/stock/disponible?article_id={$a->id}", $this->mag)->assertOk()->json();
        $this->assertEquals(7, $d['total_disponible']);
        $this->assertEquals([9, 2, 7, 0], [$d['sites'][0]['quantite'], $d['sites'][0]['quarantaine'], $d['sites'][0]['disponible'],
            $d['sites'][0]['en_transit']]);
        $this->assertSame(0, count($this->getJson("/v1/stock/disponible?article_id={$a->id}",
            $this->connecterAvec(['stock.consulter'], [$this->creerSite()]))->json('sites')));
    }

    public function test_la_base_interdit_de_reecrire_bons_compteurs_et_journal(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 2]])->json();

        // Chaque essai dans un point de sauvegarde : l'erreur n'interrompt pas la transaction du test.
        $essais = [
            'modifier un bon' => fn () => DB::table('stock.pieces')->where('id', $be['id'])->update(['date_piece' => '2020-01-01']),
            'effacer un bon' => fn () => DB::table('stock.pieces')->where('id', $be['id'])->delete(),
            'reculer un compteur' => fn () => DB::table('stock.compteurs_pieces')->where('site_id', $this->site->id)->update(['dernier_numero' => 0]),
            'effacer un compteur' => fn () => DB::table('stock.compteurs_pieces')->where('site_id', $this->site->id)->delete(),
            'modifier le journal' => fn () => DB::table('socle.journal_audit')->where('entite_id', $be['id'])->update(['action' => 'X']),
            'effacer le journal' => fn () => DB::table('socle.journal_audit')->where('entite_id', $be['id'])->delete(),
        ];
        foreach ($essais as $nom => $essai) {
            try {
                DB::transaction($essai);
                $this->fail("La base aurait dû refuser : {$nom}.");
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // L'annulation reste possible, une seule fois
        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        try {
            DB::transaction(fn () => DB::table('stock.pieces')->where('id', $be['id'])->update(['statut' => 'VALIDE']));
            $this->fail('Un bon annulé ne doit pas pouvoir redevenir valide.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
