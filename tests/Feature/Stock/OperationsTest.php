<?php

namespace Tests\Feature\Stock;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Ajustements (AJ), déplacements internes, mise en quarantaine et libération (DP). */
class OperationsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    public function test_ajustements_positifs_et_negatifs_avec_motif(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();

        $casse = $this->ajustement('CASSE', [['article_id' => $a->id, 'quantite' => -3]], ['motif' => 'Chute du rayonnage'])
            ->assertCreated()->json();
        $this->assertStringStartsWith("AJ-{$this->site->code}-", $casse['numero']);
        $this->assertSame('Chute du rayonnage', $casse['motif']);
        $this->assertSame('Casse', $casse['libelle_nature']);
        $this->assertSame(-1, $casse['lignes'][0]['sens']);
        $this->ajustement('TROUVE_EN_STOCK', [['article_id' => $a->id, 'quantite' => 1]])->assertCreated();
        $this->assertEquals(8, $this->enStock($a));

        $this->ajustement('CASSE', [['article_id' => $a->id, 'quantite' => 2]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'SIGNE_INCOHERENT');
        $this->ajustement('ECART_CONSTATE', [['article_id' => $a->id, 'quantite' => -20]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT');
        $this->ajustement('PERTE', [['article_id' => $a->id, 'quantite' => -1]], ['motif' => ''])->assertStatus(422);
        $this->ajustement('PERTE', [['article_id' => $a->id, 'quantite' => 0]])->assertStatus(422);

        // Un ajustement s'annule comme un autre bon
        $this->postJson("/v1/stock/bons/{$casse['id']}/annuler", ['motif' => 'Casse finalement réparée'], $this->mag)->assertOk();
        $this->assertEquals(11, $this->enStock($a));
    }

    public function test_ajustement_reserve_aux_responsables(): void
    {
        $a = $this->article();
        $magasinier = $this->connecterAvec(['stock.consulter', 'stock.entree.saisir', 'stock.sortie.saisir'], [$this->site]);
        $this->ajustement('TROUVE_EN_STOCK', [['article_id' => $a->id, 'quantite' => 1]], [], $magasinier)->assertForbidden();
    }

    public function test_deplacement_entre_emplacements(): void
    {
        $a = $this->article();
        $rayon = $this->emplacement('ESR');
        $general = $this->general();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();

        $bon = $this->deplacement('DEPLACEMENT', [['article_id' => $a->id, 'quantite' => 4,
            'emplacement_depart_id' => $general['id'], 'emplacement_arrivee_id' => $rayon['id']]])->assertCreated()->json();
        $this->assertStringStartsWith("DP-{$this->site->code}-", $bon['numero']);
        $this->assertSame([[-1, 'GENERAL'], [1, $rayon['code']]], array_map(fn ($l) => [$l['sens'], $l['emplacement']], $bon['lignes']));
        $this->assertEquals(4, $this->enStock($a, $rayon['id']));
        $this->assertEquals(5, $this->enStock($a));                      // le total du site ne change pas

        $this->deplacement('DEPLACEMENT', [['article_id' => $a->id, 'quantite' => 2,
            'emplacement_depart_id' => $general['id'], 'emplacement_arrivee_id' => $rayon['id']]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT')->assertJsonPath('erreur.details.disponible', 1);
        $this->deplacement('DEPLACEMENT', [['article_id' => $a->id, 'quantite' => 1,
            'emplacement_depart_id' => $rayon['id'], 'emplacement_arrivee_id' => $rayon['id']]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'MEME_EMPLACEMENT');
    }

    public function test_mise_en_quarantaine_et_liberation(): void
    {
        $a = $this->article();
        $q = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $general = $this->general();
        $this->entree([['article_id' => $a->id, 'quantite' => 6]])->assertCreated();
        $versQ = [['article_id' => $a->id, 'quantite' => 2, 'emplacement_depart_id' => $general['id'], 'emplacement_arrivee_id' => $q['id']]];
        $deQ = [['article_id' => $a->id, 'quantite' => 2, 'emplacement_depart_id' => $q['id'], 'emplacement_arrivee_id' => $general['id']]];

        // La quarantaine ne se touche pas par un simple déplacement, et la mise en quarantaine demande un motif
        $this->deplacement('DEPLACEMENT', $versQ)->assertStatus(400)->assertJsonPath('erreur.code', 'NATURE_DEPLACEMENT');
        $this->deplacement('MISE_EN_QUARANTAINE', $versQ)->assertStatus(400)->assertJsonPath('erreur.code', 'MOTIF_OBLIGATOIRE');
        $this->deplacement('MISE_EN_QUARANTAINE', $versQ, ['motif' => 'Câbles abîmés, à expertiser'])->assertCreated();
        $this->assertEquals(2, $this->enStock($a, $q['id']));
        $this->sortie([['article_id' => $a->id, 'quantite' => 5]])->assertStatus(400)->assertJsonPath('erreur.details.disponible', 4);

        // Un magasinier peut mettre en quarantaine mais pas libérer
        $magasinier = $this->connecterAvec(['stock.consulter', 'stock.deplacement.saisir'], [$this->site]);
        $this->deplacement('LIBERATION_QUARANTAINE', $deQ, ['motif' => 'Expertise favorable'], $magasinier)
            ->assertForbidden()->assertJsonPath('erreur.code', 'SITE_NON_AUTORISE');

        $liberation = $this->deplacement('LIBERATION_QUARANTAINE', $deQ, ['motif' => 'Expertise favorable'])->assertCreated()->json();
        $this->assertSame('Libération de quarantaine', $liberation['libelle_nature']);
        $this->assertEquals(0, $this->enStock($a, $q['id']));
        $this->sortie([['article_id' => $a->id, 'quantite' => 6]])->assertCreated();
    }

    public function test_annuler_une_mise_en_quarantaine_demande_le_droit_de_liberer(): void
    {
        $a = $this->article();
        $q = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $general = $this->general();
        $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated();
        $bon = $this->deplacement('MISE_EN_QUARANTAINE', [['article_id' => $a->id, 'quantite' => 3,
            'emplacement_depart_id' => $general['id'], 'emplacement_arrivee_id' => $q['id']]], ['motif' => 'Lot douteux'])->json();

        $sansLiberation = $this->connecterAvec(['stock.consulter', 'stock.annuler'], [$this->site]);
        $this->postJson("/v1/stock/bons/{$bon['id']}/annuler", ['motif' => 'Erreur de saisie'], $sansLiberation)->assertForbidden();
        $this->postJson("/v1/stock/bons/{$bon['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->assertEquals(3, $this->enStock($a, $general['id']));
    }
}
