<?php

namespace Tests\Feature\Stock;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Inventaires : photo du stock, zone gelée, comptage à l'aveugle, validation par une autre personne, ajustement. */
class InventairesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    /** Compteur : compte, mais ne voit pas les quantités attendues et ne valide pas. */
    private array $compteur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->compteur = $this->connecterAvec(['stock.consulter', 'stock.inventaire.compter'], [$this->site]);
    }

    private function ouvrir(string $type, array $champs = []): TestResponse
    {
        return $this->postJson('/v1/stock/inventaires', ['site_id' => $this->site->id, 'type_inventaire' => $type, ...$champs], $this->mag);
    }

    /** Ligne de la feuille pour cet article (et cet emplacement). */
    private function ligne(array $inventaire, string $reference, ?string $emplacement = null): array
    {
        return collect($inventaire['lignes'])->first(fn ($l) => $l['reference'] === $reference
            && ($emplacement === null || $l['emplacement'] === $emplacement));
    }

    private function compter(string $id, array $lignes, ?array $entetes = null): TestResponse
    {
        return $this->postJson("/v1/stock/inventaires/{$id}/comptage", ['lignes' => $lignes], $entetes ?? $this->compteur);
    }

    public function test_inventaire_complet_a_l_aveugle_puis_ajustement(): void
    {
        $a = $this->article();
        $b = $this->article();
        $rayon = $this->emplacement('ESR');
        $this->entree([['article_id' => $a->id, 'quantite' => 10], ['article_id' => $b->id, 'quantite' => 3, 'emplacement_id' => $rayon['id']]])
            ->assertCreated();

        $inv = $this->ouvrir('COMPLET', ['libelle' => 'Inventaire de fin d\'année'])->assertCreated()->json();
        $this->assertStringStartsWith("INV-{$this->site->code}-", $inv['numero']);
        $this->assertCount(2, $inv['lignes']);
        $this->ouvrir('PARTIEL', ['emplacement_ids' => [$rayon['id']]])->assertStatus(409)->assertJsonPath('erreur.code', 'INVENTAIRE_DEJA_OUVERT');

        // La zone est gelée
        $this->entree([['article_id' => $a->id, 'quantite' => 1]])->assertStatus(400)->assertJsonPath('erreur.code', 'INVENTAIRE_EN_COURS');

        // Comptage à l'aveugle : le compteur ne voit pas la quantité attendue
        $feuille = $this->getJson("/v1/stock/inventaires/{$inv['id']}", $this->compteur)->assertOk()->json();
        $this->assertFalse($feuille['voit_ecarts']);
        $this->assertArrayNotHasKey('quantite_theorique', $feuille['lignes'][0]);
        $this->compter($inv['id'], [['ligne_id' => $this->ligne($feuille, $a->reference)['id'], 'quantite_comptee' => 8]])->assertOk();

        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)->assertStatus(400)
            ->assertJsonPath('erreur.code', 'LIGNES_NON_COMPTEES');
        $this->compter($inv['id'], [['ligne_id' => $this->ligne($feuille, $b->reference)['id'], 'quantite_comptee' => 3]])->assertOk();
        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->compteur)->assertForbidden();

        // Le responsable voit les écarts et valide
        $avant = $this->getJson("/v1/stock/inventaires/{$inv['id']}", $this->mag)->json();
        $this->assertSame(1, $avant['nb_ecarts']);
        $this->assertEquals(-2, $this->ligne($avant, $a->reference)['ecart']);
        $valide = $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)->assertOk()->json();
        $this->assertSame('VALIDE', $valide['statut']);
        $this->assertStringStartsWith("AJ-{$this->site->code}-", $valide['bon_ajustement']);
        $this->assertEquals(8, $this->enStock($a));
        $this->assertEquals(3, $this->enStock($b));

        // Zone libérée ; l'ajustement d'inventaire ne s'annule pas ; l'audit reste conforme
        $this->entree([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();
        $aj = $this->getJson("/v1/stock/bons?type_piece=AJ&site_id={$this->site->id}", $this->mag)->json('elements.0');
        $this->postJson("/v1/stock/bons/{$aj['id']}/annuler", ['motif' => 'Essai d\'annulation'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_le_valideur_ne_doit_pas_avoir_compte(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 2]])->assertCreated();
        $inv = $this->ouvrir('COMPLET')->json();
        $this->compter($inv['id'], [['ligne_id' => $inv['lignes'][0]['id'], 'quantite_comptee' => 2]], $this->mag)->assertOk();
        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)
            ->assertForbidden()->assertJsonPath('erreur.code', 'VALIDATION_PAR_LE_COMPTEUR');

        // Annulation : rien ne change, la zone est libérée
        $this->postJson("/v1/stock/inventaires/{$inv['id']}/annuler", ['motif' => 'Comptage à refaire'], $this->mag)
            ->assertOk()->assertJsonPath('statut', 'ANNULE');
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();
        $this->compter($inv['id'], [['ligne_id' => $inv['lignes'][0]['id'], 'quantite_comptee' => 1]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'INVENTAIRE_CLOS');
    }

    public function test_inventaire_partiel_et_article_trouve_hors_feuille(): void
    {
        $a = $this->article();
        $trouve = $this->article();
        $rayon = $this->emplacement('ESR');
        $this->entree([['article_id' => $a->id, 'quantite' => 4, 'emplacement_id' => $rayon['id']], ['article_id' => $a->id, 'quantite' => 5]])
            ->assertCreated();

        $inv = $this->ouvrir('PARTIEL', ['emplacement_ids' => [$rayon['id']]])->assertCreated()->json();
        $this->assertCount(1, $inv['lignes']);
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();          // GENERAL : hors zone, libre
        // Même article, même quantité, même jour que la sortie précédente : on confirme que ce n'est pas un doublon,
        // pour que ce soit bien le gel de la zone qui réponde.
        $this->sortie([['article_id' => $a->id, 'quantite' => 1, 'emplacement_id' => $rayon['id']]], ['confirmer_doublon' => true])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'INVENTAIRE_EN_COURS');

        $url = "/v1/stock/inventaires/{$inv['id']}/lignes";
        $this->postJson($url, ['article_id' => $trouve->id, 'emplacement_id' => $this->general()['id'], 'quantite_comptee' => 2], $this->compteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'HORS_PERIMETRE');
        $this->postJson($url, ['article_id' => $trouve->id, 'emplacement_id' => $rayon['id'], 'quantite_comptee' => 2,
            'commentaire' => 'Carton non étiqueté'], $this->compteur)->assertCreated();
        $this->postJson($url, ['article_id' => $trouve->id, 'emplacement_id' => $rayon['id'], 'quantite_comptee' => 1], $this->compteur)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'LIGNE_EXISTANTE');

        $feuille = $this->getJson("/v1/stock/inventaires/{$inv['id']}", $this->compteur)->json();
        $this->compter($inv['id'], [['ligne_id' => $this->ligne($feuille, $a->reference)['id'], 'quantite_comptee' => 4]])->assertOk();
        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)->assertOk();
        $this->assertEquals(2, $this->enStock($trouve, $rayon['id']));
        $this->assertEquals(4, $this->enStock($a, $rayon['id']));
    }

    public function test_comptage_des_appareils_par_numero(): void
    {
        $s = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $n = $this->code('SN');
        $this->entree([['article_id' => $s->id, 'quantite' => 3, 'series' => ["{$n}1", "{$n}2", "{$n}3"]]])->assertCreated();

        $inv = $this->ouvrir('TOURNANT', ['article_ids' => [$s->id]])->assertCreated()->json();
        $ligne = $inv['lignes'][0]['id'];
        $this->compter($inv['id'], [['ligne_id' => $ligne, 'quantite_comptee' => 3, 'series' => ["{$n}1", "{$n}3"]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_NOMBRE');
        $this->compter($inv['id'], [['ligne_id' => $ligne, 'quantite_comptee' => 3, 'series' => ["{$n}1", "{$n}3", "{$n}9"]]])->assertOk();

        $avant = $this->getJson("/v1/stock/inventaires/{$inv['id']}", $this->mag)->json('lignes.0');
        $this->assertSame(["{$n}2"], $avant['series_manquantes']);
        $this->assertSame(["{$n}9"], $avant['series_en_trop']);

        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)->assertOk();
        $statut = fn ($numero) => $this->getJson("/v1/stock/series?recherche={$numero}", $this->mag)->json('elements.0.statut');
        $this->assertSame('PERDU', $statut("{$n}2"));
        $this->assertSame('EN_STOCK', $statut("{$n}9"));
        $this->assertEquals(3, $this->enStock($s));
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_perimetres_et_inventaire_clos_immuable(): void
    {
        $a = $this->article();
        $vide = $this->emplacement('ESV');
        $this->ouvrir('TOURNANT')->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLES_OBLIGATOIRES');
        $this->ouvrir('PARTIEL')->assertStatus(400)->assertJsonPath('erreur.code', 'PERIMETRE_OBLIGATOIRE');
        $this->ouvrir('COMPLET', ['article_ids' => [$a->id]])->assertStatus(400)->assertJsonPath('erreur.code', 'PERIMETRE_COMPLET');
        $this->ouvrir('PARTIEL', ['emplacement_ids' => [$vide['id']]])->assertStatus(400)->assertJsonPath('erreur.code', 'RIEN_A_COMPTER');

        // Comptage tournant d'un article sans stock : une ligne à zéro à compter quand même
        $inv = $this->ouvrir('TOURNANT', ['article_ids' => [$a->id]])->assertCreated()->json();
        $this->assertSame('GENERAL', $inv['lignes'][0]['emplacement']);
        $this->compter($inv['id'], [['ligne_id' => $inv['lignes'][0]['id'], 'quantite_comptee' => 0]])->assertOk();
        $this->postJson("/v1/stock/inventaires/{$inv['id']}/valider", [], $this->mag)->assertOk()->assertJsonPath('bon_ajustement', null);

        try {
            DB::transaction(fn () => DB::table('stock.inventaires')->where('id', $inv['id'])->update(['statut' => 'EN_COURS']));
            $this->fail('Un inventaire validé ne doit pas pouvoir être rouvert.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
