<?php

namespace Tests\Feature\Stock;

use App\Commun\Dates;
use App\Modules\Catalogue\Services\Utilisation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Bons d'entrée et de sortie, numérotation sans trou, stock jamais négatif, annulation par contre-passation. */
class MouvementsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    public function test_entree_numerotee_sans_trou_et_stock_augmente(): void
    {
        $a = $this->article();
        $bon = $this->entree([['article_id' => $a->id, 'quantite' => 10]], ['fournisseur' => '  Huawei   Congo '])->assertCreated()->json();

        $this->assertSame("BE-{$this->site->code}".$this->suffixe(1), $bon['numero']);
        $this->assertSame('VALIDE', $bon['statut']);
        $this->assertSame('Huawei Congo', $bon['fournisseur']);
        $this->assertSame('GENERAL', $bon['lignes'][0]['emplacement']);       // pas d'emplacement : GENERAL
        $this->assertEquals(10, $bon['lignes'][0]['quantite']);

        $this->assertStringEndsWith($this->suffixe(2), $this->entree([['article_id' => $a->id, 'quantite' => 5]])->json('numero'));
        $this->assertEquals(15, $this->enStock($a));
        $this->assertDatabaseHas('socle.journal_audit', ['entite' => 'piece', 'entite_id' => $bon['id'], 'action' => 'CREATION']);
    }

    public function test_une_sortie_refusee_ne_consomme_pas_de_numero(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated();

        $this->sortie([['article_id' => $a->id, 'quantite' => 5]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT')->assertJsonPath('erreur.details.disponible', 3);
        $this->assertEquals(3, $this->enStock($a));

        $bon = $this->sortie([['article_id' => $a->id, 'quantite' => 2]], ['demandeur' => 'M. Ngoma'])->assertCreated()->json();
        $this->assertSame("BS-{$this->site->code}".$this->suffixe(1), $bon['numero']);  // le refus n'a pas laissé de trou
        $this->assertSame(-1, $bon['lignes'][0]['sens']);
        $this->assertEquals(1, $this->enStock($a));
    }

    public function test_prelevement_automatique_par_ordre_sans_toucher_a_la_quarantaine(): void
    {
        $a = $this->article();
        $rayon = $this->emplacement('ESA', ['ordre_prelevement' => 10]);
        $quarantaine = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $this->entree([
            ['article_id' => $a->id, 'quantite' => 2, 'emplacement_id' => $rayon['id']],
            ['article_id' => $a->id, 'quantite' => 5],
            ['article_id' => $a->id, 'quantite' => 4, 'emplacement_id' => $quarantaine['id']],
        ])->assertCreated();

        // 6 demandés : 2 du rayon (prélevé en premier), puis 4 de GENERAL ; la quarantaine n'est pas touchée
        $lignes = $this->sortie([['article_id' => $a->id, 'quantite' => 6]])->assertCreated()->json('lignes');
        $this->assertSame([[$rayon['code'], 2], ['GENERAL', 4]],
            array_map(fn ($l) => [$l['emplacement'], (int) $l['quantite']], $lignes));
        $this->assertEquals(4, $this->enStock($a, $quarantaine['id']));

        // Il reste 1 utilisable (+ 4 bloqués) : 2 demandés, c'est insuffisant
        $this->sortie([['article_id' => $a->id, 'quantite' => 2]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT')->assertJsonPath('erreur.details.disponible', 1);

        // La quarantaine ne sort que par une mise au rebut ou un retour fournisseur
        $ligneQ = [['article_id' => $a->id, 'quantite' => 4, 'emplacement_id' => $quarantaine['id']]];
        $this->sortie($ligneQ)->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_BLOQUE');
        $this->sortie($ligneQ, ['nature' => 'REBUT'])->assertCreated();
        $this->assertEquals(0, $this->enStock($a, $quarantaine['id']));
    }

    public function test_les_quantites_respectent_l_unite(): void
    {
        $piece = $this->article('U');
        $cable = $this->article('M');           // 2 décimales
        $this->entree([['article_id' => $piece->id, 'quantite' => 1.5]])->assertStatus(400)->assertJsonPath('erreur.code', 'QUANTITE_ENTIERE');
        $this->entree([['article_id' => $cable->id, 'quantite' => 2.555]])->assertStatus(400)->assertJsonPath('erreur.code', 'TROP_DE_DECIMALES');
        $this->entree([['article_id' => $cable->id, 'quantite' => 0]])->assertStatus(422);

        $this->entree([['article_id' => $cable->id, 'quantite' => 2.5]])->assertCreated();
        $this->sortie([['article_id' => $cable->id, 'quantite' => '0.75']])->assertCreated();
        $this->assertEquals(1.75, $this->enStock($cable));
    }

    public function test_date_future_refusee_et_doublon_probable_signale(): void
    {
        $a = $this->article();
        $ligne = [['article_id' => $a->id, 'quantite' => 7]];
        $this->entree($ligne, ['date_piece' => Dates::aujourdhui()->addDay()->toDateString()])->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_FUTURE');

        $premier = $this->entree($ligne)->assertCreated()->json('numero');
        $this->entree($ligne)->assertStatus(409)->assertJsonPath('erreur.code', 'DOUBLON_PROBABLE')->assertJsonPath('erreur.details.bon', $premier);
        $this->entree($ligne, ['confirmer_doublon' => true])->assertCreated();
        $this->assertEquals(14, $this->enStock($a));
    }

    public function test_annulation_par_contre_passation(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 10]])->json();

        $annule = $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Saisie en double'], $this->mag)->assertOk()->json();
        $this->assertSame('ANNULE', $annule['statut']);
        $this->assertSame("AN-{$this->site->code}".$this->suffixe(1), $annule['annulee_par']);
        $this->assertSame('Saisie en double', $annule['motif_annulation']);
        $this->assertEquals(0, $this->enStock($a));

        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Encore une fois'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEJA_ANNULE');
        $an = $this->getJson('/v1/stock/bons?type_piece=AN&site_id='.$this->site->id, $this->mag)->json('elements.0');
        $this->assertSame($be['numero'], $this->getJson("/v1/stock/bons/{$an['id']}", $this->mag)->json('piece_origine'));
        $this->postJson("/v1/stock/bons/{$an['id']}/annuler", ['motif' => 'Annuler l annulation'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
    }

    public function test_une_entree_deja_sortie_ne_s_annule_pas_avant_la_sortie(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 5]])->json();
        $bs = $this->sortie([['article_id' => $a->id, 'quantite' => 3]])->json();

        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Matériel non remis'], $this->mag)->assertOk();
        $this->assertEquals(5, $this->enStock($a));
        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->assertEquals(0, $this->enStock($a));
    }

    public function test_hors_perimetre_et_sans_droit(): void
    {
        $a = $this->article();
        $autre = $this->creerSite();
        $this->postJson('/v1/stock/entrees', ['site_id' => $autre->id, 'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $this->mag)
            ->assertForbidden()->assertJsonPath('erreur.code', 'SITE_NON_AUTORISE');
        $this->getJson("/v1/stock/etat?site_id={$autre->id}", $this->mag)->assertNotFound();

        $lecteur = $this->connecterAvec(['stock.consulter'], [$this->site]);
        $this->entree([['article_id' => $a->id, 'quantite' => 1]], [], $lecteur)->assertForbidden();
        $this->getJson("/v1/stock/etat?site_id={$this->site->id}", $lecteur)->assertOk();
    }

    public function test_articles_inconnus_inactifs_ou_suivis_par_serie(): void
    {
        $this->entree([['article_id' => '00000000-0000-0000-0000-000000000001', 'quantite' => 1]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_INCONNU');
        $inactif = $this->article('U', ['actif' => false]);
        $this->entree([['article_id' => $inactif->id, 'quantite' => 1]])->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_INACTIF');
        $serie = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $this->entree([['article_id' => $serie->id, 'quantite' => 1]])->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_NOMBRE');
    }

    public function test_un_article_mouvemente_est_signale_au_catalogue(): void
    {
        $a = $this->article();
        $this->assertNull(Utilisation::raison($a->id));
        $this->entree([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();
        $this->assertSame('il a des mouvements de stock', Utilisation::raison($a->id));
    }

    public function test_la_base_interdit_de_modifier_un_mouvement_et_un_solde_negatif(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 2]])->assertCreated();

        // Chaque essai dans un point de sauvegarde : l'erreur n'interrompt pas la transaction du test.
        foreach ([
            fn () => DB::table('stock.mouvements')->where('article_id', $a->id)->update(['quantite' => 99]),
            fn () => DB::table('stock.mouvements')->where('article_id', $a->id)->delete(),
            fn () => DB::table('stock.stocks')->where('article_id', $a->id)->update(['quantite' => -1]),
        ] as $i => $essai) {
            try {
                DB::transaction($essai);
                $this->fail("L'essai {$i} aurait dû être refusé par la base.");
            } catch (QueryException) {
                $this->assertTrue(true);
            }
        }
        $this->assertEquals(2, $this->enStock($a));
    }
}
