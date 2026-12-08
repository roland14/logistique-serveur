<?php

namespace Tests\Feature\Stock;

use App\Commun\Dates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** État du stock, fiche de stock, liste et détail des bons, droits de consultation. */
class ConsultationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    public function test_fiche_de_stock_avec_solde_initial_et_soldes_successifs(): void
    {
        $a = $this->article();
        $hier = Dates::aujourdhui()->subDay()->toDateString();
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]], ['date_piece' => $hier])->assertCreated();
        $this->sortie([['article_id' => $a->id, 'quantite' => 4]], ['beneficiaire' => 'Équipe fibre'])->assertCreated();
        $this->entree([['article_id' => $a->id, 'quantite' => 1]], ['nature' => 'RETOUR_CHANTIER'])->assertCreated();

        $f = $this->getJson("/v1/stock/articles/{$a->id}/fiche?site_id={$this->site->id}&du={$aujourdhui}", $this->mag)->assertOk()->json();
        $this->assertEquals([10, 1, 4, 7], [$f['solde_initial'], $f['total_entrees'], $f['total_sorties'], $f['solde_final']]);
        $this->assertEquals([6, 7], array_column($f['lignes'], 'solde'));
        $this->assertSame('Équipe fibre', $f['lignes'][0]['tiers']);
        $this->assertSame('Retour de chantier', $f['lignes'][1]['nature']);

        $complete = $this->getJson("/v1/stock/articles/{$a->id}/fiche?site_id={$this->site->id}", $this->mag)->json();
        $this->assertCount(3, $complete['lignes']);
        $this->assertEquals(0, $complete['solde_initial']);
        $this->assertSame($hier, $complete['lignes'][0]['date']);
    }

    public function test_etat_du_stock_avec_quarantaine_et_recherche(): void
    {
        $a = $this->article();
        $vide = $this->article();
        $q = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $this->entree([['article_id' => $a->id, 'quantite' => 8], ['article_id' => $a->id, 'quantite' => 3, 'emplacement_id' => $q['id']],
            ['article_id' => $vide->id, 'quantite' => 2]])->assertCreated();
        $this->sortie([['article_id' => $vide->id, 'quantite' => 2]])->assertCreated();

        $url = "/v1/stock/etat?site_id={$this->site->id}";
        $lignes = collect($this->getJson($url, $this->mag)->assertOk()->json('elements'))->keyBy('reference');
        $this->assertEquals([11, 3, 8], [$lignes[$a->reference]['quantite'], $lignes[$a->reference]['quarantaine'], $lignes[$a->reference]['disponible']]);
        $this->assertFalse($lignes->has($vide->reference));                    // stock à zéro : masqué par défaut
        $this->assertSame(2, $this->getJson("{$url}&avec_zero=1", $this->mag)->json('total'));
        $this->assertSame(1, $this->getJson("{$url}&recherche=".strtolower($a->reference), $this->mag)->json('total'));
    }

    public function test_liste_et_detail_des_bons(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 4]], ['fournisseur' => 'Ericsson', 'numero_bl' => 'BL-778'])->json();
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();

        $base = "/v1/stock/bons?site_id={$this->site->id}";
        $this->assertSame(2, $this->getJson($base, $this->mag)->assertOk()->json('total'));
        $this->assertSame([$be['numero']], array_column($this->getJson("{$base}&type_piece=BE", $this->mag)->json('elements'), 'numero'));
        $this->assertSame([$be['numero']], array_column($this->getJson("{$base}&recherche=bl-778", $this->mag)->json('elements'), 'numero'));

        $detail = $this->getJson("/v1/stock/bons/{$be['id']}", $this->mag)->assertOk()->json();
        $this->assertSame('Réception fournisseur', $detail['libelle_nature']);
        $this->assertSame($a->reference, $detail['lignes'][0]['reference']);
        $this->assertSame('U', $detail['lignes'][0]['unite']);
    }

    public function test_un_bon_hors_perimetre_est_invisible(): void
    {
        $a = $this->article();
        $be = $this->entree([['article_id' => $a->id, 'quantite' => 2]])->json();

        $ailleurs = $this->connecterAvec(['stock.consulter'], [$this->creerSite()]);
        $this->getJson("/v1/stock/bons/{$be['id']}", $ailleurs)->assertNotFound();
        $this->assertSame(0, $this->getJson('/v1/stock/bons?recherche='.$be['numero'], $ailleurs)->json('total'));
        $this->getJson("/v1/stock/articles/{$a->id}/fiche?site_id={$this->site->id}", $ailleurs)->assertNotFound();

        $partout = $this->connecterAvec(['stock.consulter'], '*');
        $this->getJson("/v1/stock/bons/{$be['id']}", $partout)->assertOk();

        $sansDroit = $this->entetes($this->jeton($this->creerUtilisateur()->identifiant));
        $this->getJson('/v1/stock/etat', $sansDroit)->assertForbidden();
    }

    public function test_roles_standards_recoivent_les_permissions_du_stock(): void
    {
        $this->artisan('socle:permissions')->assertSuccessful();
        $roles = collect($this->getJson('/v1/admin/roles', $this->entetes($this->jeton($this->admin, self::MDP_ADMIN)))->json())->keyBy('code');
        $this->assertContains('stock.sortie.saisir', $roles['MAGASINIER']['permissions']);
        $this->assertNotContains('stock.annuler', $roles['MAGASINIER']['permissions']);
        $this->assertContains('stock.annuler', $roles['CHEF_MAG']['permissions']);
        $this->assertEqualsCanonicalizing(['stock.consulter', 'stock.audit'],
            array_values(array_filter($roles['AUDITEUR']['permissions'], fn ($p) => str_starts_with($p, 'stock.'))));
        $this->assertNotContains('stock.quarantaine.liberer', $roles['MAGASINIER']['permissions']);
        $this->assertContains('stock.quarantaine.liberer', $roles['CHEF_MAG']['permissions']);
    }
}
