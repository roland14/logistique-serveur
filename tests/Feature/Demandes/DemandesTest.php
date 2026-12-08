<?php

namespace Tests\Feature\Demandes;

use App\Commun\Dates;
use App\Modules\Catalogue\Services\Utilisation;
use App\Modules\Socle\Models\Direction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Demandes de matériel : saisie par le magasinier, approbation, service en plusieurs fois, clôture, annulation. */
class DemandesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private const DROITS_DEMANDES = ['demandes.consulter', 'demandes.saisir', 'demandes.approuver', 'demandes.gerer'];

    /** Magasinier qui saisit les demandes pour les directions. */
    private array $saisie;

    /** Chef magasin : approuve, sert, clôture. */
    private array $chef;

    private Direction $direction;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->saisie = $this->connecterAvec(['demandes.consulter', 'demandes.saisir', 'stock.consulter'], [$this->site]);
        $this->chef = $this->connecterAvec([...self::TOUS_DROITS_STOCK, ...self::DROITS_DEMANDES], [$this->site]);
        $this->direction = Direction::create(['code' => $this->code('ESD'), 'nom' => 'Direction technique'])->refresh();
    }

    private function saisir(array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $this->direction->id,
            'demandeur' => 'M. Okemba', 'service' => 'Exploitation réseau', 'objet' => 'Réparation fibre Mfilou',
            'lignes' => $lignes, ...$champs], $entetes ?? $this->saisie);
    }

    private function action(string $id, string $action, array $corps = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson("/v1/demandes/{$id}/{$action}", $corps, $entetes ?? $this->chef);
    }

    private function ligne(array $demande, string $articleId): array
    {
        return collect($demande['lignes'])->firstWhere('article_id', $articleId);
    }

    public function test_cycle_complet_saisie_approbation_service_en_deux_fois_cloture(): void
    {
        $a = $this->article();
        $b = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 20], ['article_id' => $b->id, 'quantite' => 2]])->assertCreated();

        $d = $this->saisir([['article_id' => $a->id, 'quantite' => 10], ['article_id' => $b->id, 'quantite' => 4]])->assertCreated()->json();
        $this->assertSame("DEM-{$this->site->code}".$this->suffixe(1), $d['numero']);
        $this->assertSame(['SOUMISE', 'MAGASIN'], [$d['statut'], $d['canal']]);
        $this->assertEquals(20, $this->ligne($d, $a->id)['disponible_magasin']);
        $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $this->ligne($d, $a->id)['id'], 'quantite' => 1]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');      // pas encore approuvée

        $la = $this->ligne($d, $a->id)['id'];
        $lb = $this->ligne($d, $b->id)['id'];
        $d = $this->action($d['id'], 'approuver', ['lignes' => [['ligne_id' => $la, 'quantite_approuvee' => 6]],
            'commentaire' => 'Quantité ramenée au besoin réel'])->assertOk()->json();
        $this->assertSame('APPROUVEE', $d['statut']);
        $this->assertEquals([6, 4], [$this->ligne($d, $a->id)['quantite_approuvee'], $this->ligne($d, $b->id)['quantite_approuvee']]);

        // Premier service : 4 de A
        $servi = $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $la, 'quantite' => 4]]])->assertCreated()->json();
        $this->assertStringStartsWith("BS-{$this->site->code}-", $servi['bon_sortie']);
        $this->assertSame('PARTIELLE', $servi['avancement']);
        $this->assertEquals(2, $this->ligne($servi, $a->id)['reste_a_servir']);
        $bon = $this->getJson("/v1/stock/bons/{$servi['bon_sortie_id']}", $this->chef)->json();
        $this->assertSame([$d['numero'], 'Sortie sur demande'], [$bon['reference_externe'], $bon['libelle_nature']]);

        $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $la, 'quantite' => 3]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEPASSE_RESTE')->assertJsonPath('erreur.details.reste', 2);
        $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $lb, 'quantite' => 4]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_INSUFFISANT');

        // Deuxième service : le reste de A et ce qu'il y a de B
        $servi = $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $la, 'quantite' => 2], ['ligne_id' => $lb, 'quantite' => 2]]])
            ->assertCreated()->json();
        $this->assertCount(2, $servi['bons_de_sortie']);
        $this->assertSame(1, $this->getJson("/v1/demandes?a_servir=1&site_id={$this->site->id}", $this->chef)->json('total'));

        // B ne sera pas réapprovisionné à temps : on clôture le reliquat
        $clos = $this->action($d['id'], 'cloturer', ['motif' => 'Reliquat abandonné, câble remplacé'])->assertOk()->json();
        $this->assertSame(['CLOTUREE', 'PARTIELLE'], [$clos['statut'], $clos['avancement']]);
        $this->assertSame(0, $this->getJson("/v1/demandes?a_servir=1&site_id={$this->site->id}", $this->chef)->json('total'));
        $this->assertEquals(14, $this->enStock($a));
        $this->assertSame(['CREATION', 'APPROBATION', 'SERVICE', 'SERVICE', 'CLOTURE'], array_column($clos['historique'], 'action'));
    }

    public function test_annuler_le_bon_de_sortie_rend_la_quantite_a_servir(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();
        $d = $this->saisir([['article_id' => $a->id, 'quantite' => 3]])->json();
        $this->action($d['id'], 'approuver')->assertOk();
        $servi = $this->action($d['id'], 'servir', ['lignes' => [['ligne_id' => $d['lignes'][0]['id'], 'quantite' => 3]]])->json();
        $this->assertSame('SERVIE', $servi['avancement']);

        $this->postJson("/v1/stock/bons/{$servi['bon_sortie_id']}/annuler", ['motif' => 'Matériel non retiré'], $this->chef)->assertOk();
        $apres = $this->getJson("/v1/demandes/{$d['id']}", $this->chef)->json();
        $this->assertSame('NON_SERVIE', $apres['avancement']);
        $this->assertEquals(3, $apres['lignes'][0]['reste_a_servir']);
        $this->assertSame('ANNULE', $apres['bons_de_sortie'][0]['statut']);
        $this->assertSame(1, $this->getJson("/v1/demandes?a_servir=1&site_id={$this->site->id}", $this->chef)->json('total'));
    }

    public function test_rejet_annulation_et_statuts(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();

        // L'auteur annule sa demande tant qu'elle attend
        $d1 = $this->saisir([['article_id' => $a->id, 'quantite' => 1]])->json();
        $this->action($d1['id'], 'annuler', ['motif' => 'Saisie en double'], $this->saisie)->assertOk()->assertJsonPath('statut', 'ANNULEE');

        // Rejet avec motif ; ensuite plus rien n'est possible
        $d2 = $this->saisir([['article_id' => $a->id, 'quantite' => 2]])->json();
        $this->action($d2['id'], 'rejeter', ['motif' => 'Matériel non adapté'])->assertOk()->assertJsonPath('statut', 'REJETEE');
        $this->action($d2['id'], 'approuver')->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');

        // Approuvée : l'auteur ne peut plus annuler seul ; servie en partie : on clôture, on n'annule plus
        $d3 = $this->saisir([['article_id' => $a->id, 'quantite' => 2]])->json();
        $this->action($d3['id'], 'approuver')->assertOk();
        $this->action($d3['id'], 'annuler', ['motif' => 'Plus besoin'], $this->saisie)->assertForbidden();
        $this->action($d3['id'], 'servir', ['lignes' => [['ligne_id' => $d3['lignes'][0]['id'], 'quantite' => 1]]])->assertCreated();
        $this->action($d3['id'], 'annuler', ['motif' => 'Plus besoin'])->assertStatus(400)->assertJsonPath('erreur.code', 'DEJA_SERVIE');

        try {
            DB::transaction(fn () => DB::table('demandes.demandes')->where('id', $d2['id'])->update(['statut' => 'SOUMISE']));
            $this->fail('Une demande rejetée ne doit pas pouvoir être rouverte.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_controles_a_la_saisie_et_a_l_approbation(): void
    {
        $a = $this->article();
        $this->saisir([['article_id' => $a->id, 'quantite' => 1], ['article_id' => $a->id, 'quantite' => 2]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_EN_DOUBLE');
        $this->saisir([['article_id' => $a->id, 'quantite' => 1]], ['date_souhaitee' => Dates::aujourdhui()->subDay()->toDateString()])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_SOUHAITEE_PASSEE');
        $this->saisir([['article_id' => $a->id, 'quantite' => 1.5]])->assertStatus(400)->assertJsonPath('erreur.code', 'QUANTITE_ENTIERE');

        $d = $this->saisir([['article_id' => $a->id, 'quantite' => 3]])->json();
        $ligne = $d['lignes'][0]['id'];
        $this->action($d['id'], 'approuver', ['lignes' => [['ligne_id' => $ligne, 'quantite_approuvee' => 4]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'APPROUVE_SUPERIEUR');
        $this->action($d['id'], 'approuver', ['lignes' => [['ligne_id' => $ligne, 'quantite_approuvee' => 0]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'RIEN_APPROUVE');

        // Celui qui saisit n'approuve pas sa propre demande
        $propre = $this->saisir([['article_id' => $a->id, 'quantite' => 1]], [], $this->chef)->json();
        $this->action($propre['id'], 'approuver')->assertForbidden()->assertJsonPath('erreur.code', 'APPROBATION_PAR_LE_DEMANDEUR');

        // Un article demandé ne peut plus être supprimé du catalogue
        $this->assertSame('il figure dans des demandes', Utilisation::raison($a->id));
    }

    public function test_liste_urgentes_d_abord_et_perimetre(): void
    {
        $a = $this->article();
        $normale = $this->saisir([['article_id' => $a->id, 'quantite' => 1]])->json();
        $urgente = $this->saisir([['article_id' => $a->id, 'quantite' => 2]], ['priorite' => 'URGENTE', 'objet' => 'Panne liaison Oyo'])->json();

        $liste = $this->getJson("/v1/demandes?site_id={$this->site->id}", $this->chef)->assertOk()->json('elements');
        $this->assertSame([$urgente['numero'], $normale['numero']], array_column($liste, 'numero'));
        $this->assertSame([$urgente['numero']], array_column($this->getJson("/v1/demandes?site_id={$this->site->id}&recherche=oyo",
            $this->chef)->json('elements'), 'numero'));

        $ailleurs = $this->connecterAvec(self::DROITS_DEMANDES, [$this->creerSite()]);
        $this->getJson("/v1/demandes/{$normale['id']}", $ailleurs)->assertNotFound();
        $this->action($normale['id'], 'approuver', [], $ailleurs)->assertNotFound();
        $this->saisir([['article_id' => $a->id, 'quantite' => 1]], [], $ailleurs)->assertForbidden();
    }
}
