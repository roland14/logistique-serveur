<?php

namespace Tests\Feature\Administration;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Suppressions définitives par l'administrateur : bons validés (stock défait) et articles sans mouvement. */
class SuppressionsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_supprimer_un_bon_valide_defait_le_stock(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'admin.donnees.supprimer'], [$this->site]);
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated()->json();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();
        $this->assertEquals(15, $this->enStock($a));

        // Sans le droit : refusé ; la base refuse aussi l'effacement direct
        $this->postJson("/v1/admin/bons/{$be['id']}/supprimer", ['motif' => 'Bon de test'], $this->mag)->assertForbidden();
        try {
            DB::transaction(fn () => DB::table('stock.pieces')->where('id', $be['id'])->delete());
            $this->fail("L'effacement direct d'un bon aurait dû être refusé.");
        } catch (\Illuminate\Database\QueryException) {
        }

        $apercu = $this->getJson("/v1/admin/bons/{$be['id']}/suppression", $admin)->assertOk()->json();
        $this->assertSame([], $apercu['bloquants']);
        $this->assertCount(1, $apercu['lignes']);

        $this->postJson("/v1/admin/bons/{$be['id']}/supprimer", ['motif' => 'Bon de test'], $admin)->assertOk();
        $this->assertEquals(5, $this->enStock($a));
        $this->assertFalse(DB::table('stock.pieces')->where('id', $be['id'])->exists());
        $this->assertSame(0, DB::table('stock.pieces')->where('piece_origine_id', $be['id'])->count());
        $this->assertTrue(DB::table('socle.journal_audit')->where('action', 'SUPPRESSION_ADMIN')->where('entite_id', $be['id'])->exists());

        // Après la suppression, la protection de la base est revenue
        $autre = DB::table('stock.pieces')->where('site_id', $this->site->id)->value('id');
        try {
            DB::transaction(fn () => DB::table('stock.pieces')->where('id', $autre)->delete());
            $this->fail('La protection des bons aurait dû revenir après la suppression.');
        } catch (\Illuminate\Database\QueryException) {
        }
    }

    public function test_bon_d_entree_deja_consomme_ne_se_supprime_pas(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'admin.donnees.supprimer'], [$this->site]);
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated()->json();
        $this->sortie([['article_id' => $a->id, 'quantite' => 8]])->assertCreated();
        $this->postJson("/v1/admin/bons/{$be['id']}/supprimer", ['motif' => 'Bon de test'], $admin)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
        $this->assertEquals(2, $this->enStock($a));
    }

    public function test_supprimer_un_article(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'admin.donnees.supprimer'], [$this->site]);
        $a = $this->article();
        DB::table('stock.historique_excel')->insert(['article_id' => $a->id, 'site_id' => $this->site->id, 'date_mouvement' => '2026-03-01',
            'sens' => -1, 'quantite' => 4, 'consommation' => true]);
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated()->json();

        // Avec des mouvements : refusé, on dit quoi faire
        $apercu = $this->getJson("/v1/admin/articles/{$a->id}/suppression", $admin)->assertOk()->json();
        $this->assertNotEmpty($apercu['bloquants']);
        $this->postJson("/v1/admin/articles/{$a->id}/supprimer", ['motif' => 'Doublon import'], $admin)->assertStatus(409);

        // Son bon supprimé : l'article part, avec son historique Excel et sa ligne de stock à zéro
        $this->postJson("/v1/admin/bons/{$be['id']}/supprimer", ['motif' => 'Bon de test'], $admin)->assertOk();
        $this->postJson("/v1/admin/articles/{$a->id}/supprimer", ['motif' => 'Doublon import'], $admin)->assertOk();
        $this->assertFalse(DB::table('catalogue.articles')->where('id', $a->id)->exists());
        $this->assertSame(0, DB::table('stock.historique_excel')->where('article_id', $a->id)->count());
    }
}
