<?php

namespace Tests\Feature\Stock;

use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Valeur du stock (CUMP), seuils et suggestions de commande, réservations des demandes approuvées. */
class ValeursSeuilsReservationsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    private function etat(string $articleId): array
    {
        return collect($this->getJson("/v1/stock/etat?site_id={$this->site->id}", $this->mag)->assertOk()->json('elements'))
            ->firstWhere('article_id', $articleId);
    }

    public function test_cout_unitaire_moyen_pondere(): void
    {
        $a = $this->article();
        $bon = $this->entree([['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 100]])->assertCreated()->json();
        $this->assertEquals([100, 1000], [$bon['lignes'][0]['cout_unitaire'], $bon['lignes'][0]['valeur']]);
        $this->entree([['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 130]], ['confirmer_doublon' => true])->assertCreated();
        $this->assertEquals([115, 2300], [$this->etat($a->id)['cump'], $this->etat($a->id)['valeur']]);

        // Sortie au CUMP ; son annulation remet la même valeur
        $bs = $this->sortie([['article_id' => $a->id, 'quantite' => 5]])->assertCreated()->json();
        $this->assertEquals([115, 575], [$bs['lignes'][0]['cout_unitaire'], $bs['lignes'][0]['valeur']]);
        $this->assertEquals(1725, $this->etat($a->id)['valeur']);
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->assertEquals(2300, $this->etat($a->id)['valeur']);

        // Entrée sans prix (retour de chantier) : au CUMP, qui ne bouge pas
        $this->entree([['article_id' => $a->id, 'quantite' => 5]], ['nature' => 'RETOUR_CHANTIER'])->assertCreated();
        $this->assertEquals([115, 2875], [$this->etat($a->id)['cump'], $this->etat($a->id)['valeur']]);
        $this->assertEquals(2875, $this->getJson("/v1/stock/valorisation?site_id={$this->site->id}", $this->mag)->json('total'));
        $this->assertTrue($this->getJson("/v1/stock/controle?site_id={$this->site->id}", $this->mag)->json('conforme'));
    }

    public function test_la_derniere_unite_emporte_la_valeur_restante(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 3, 'prix_unitaire' => 10], ['article_id' => $a->id, 'quantite' => 1, 'prix_unitaire' => 11]])
            ->assertCreated();
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();
        $dernier = $this->sortie([['article_id' => $a->id, 'quantite' => 3]])->assertCreated()->json('lignes');
        $this->assertEquals(30.75, array_sum(array_column($dernier, 'valeur')));
        $this->assertEquals(0, $this->getJson("/v1/stock/valorisation?site_id={$this->site->id}", $this->mag)->json('total'));
    }

    public function test_le_transfert_garde_la_valeur(): void
    {
        $a = $this->article();
        $arrivee = $this->creerSite();
        $magArrivee = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$arrivee]);
        $this->entree([['article_id' => $a->id, 'quantite' => 4, 'prix_unitaire' => 2500]])->assertCreated();
        $t = $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 2]]], $this->mag)->assertCreated()->json();
        $this->postJson("/v1/stock/transferts/{$t['id']}/reception", [], $magArrivee)->assertOk();

        $etatArrivee = collect($this->getJson("/v1/stock/etat?site_id={$arrivee->id}", $magArrivee)->json('elements'))->firstWhere('article_id', $a->id);
        $this->assertEquals([2500, 5000], [$etatArrivee['cump'], $etatArrivee['valeur']]);
        $this->assertEquals(5000, $this->etat($a->id)['valeur']);
    }

    public function test_seuils_et_suggestions_de_commande(): void
    {
        $a = $this->article();
        $acheteur = $this->connecterAvec(['achats.consulter', 'achats.commandes.saisir', 'achats.fournisseurs.gerer', 'stock.consulter'], [$this->site]);
        $valideur = $this->connecterAvec(['achats.consulter', 'achats.commandes.valider'], [$this->site]);
        $this->entree([['article_id' => $a->id, 'quantite' => 3]])->assertCreated();

        $seuil = ['site_id' => $this->site->id, 'article_id' => $a->id, 'minimum' => 10, 'maximum' => 5];
        $this->putJson('/v1/stock/seuils', $seuil, $this->mag)->assertStatus(400)->assertJsonPath('erreur.code', 'SEUILS_INCOHERENTS');
        $ligne = $this->putJson('/v1/stock/seuils', [...$seuil, 'maximum' => 30], $this->mag)->assertOk()->json();
        $this->assertTrue($ligne['a_commander']);
        $this->assertEquals(27, $ligne['quantite_suggeree']);

        $suggestions = $this->getJson("/v1/achats/suggestions?site_id={$this->site->id}", $acheteur)->assertOk()->json();
        $this->assertSame([$a->reference], array_column($suggestions, 'reference'));

        // Une commande de 10 est validée : 3 + 10 = 13, au-dessus du minimum, plus rien à commander
        $f = $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('ESF'), 'nom' => 'Fournisseur essai'], $acheteur)->json();
        $bc = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $f['id'], 'objet' => 'Réappro',
            'lignes' => [['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 500]]], $acheteur)->json();
        $this->postJson("/v1/achats/commandes/{$bc['id']}/valider", [], $valideur)->assertOk();
        $apres = $this->getJson("/v1/stock/seuils?site_id={$this->site->id}", $this->mag)->json('0');
        $this->assertEquals([10, 13, false], [$apres['en_commande'], $apres['projete'], $apres['a_commander']]);
        $this->assertSame([], $this->getJson("/v1/achats/suggestions?site_id={$this->site->id}", $acheteur)->json());
        $this->assertSame([], $this->getJson("/v1/stock/seuils?site_id={$this->site->id}&sous_minimum=1", $this->mag)->json());
    }

    public function test_les_demandes_approuvees_reservent_le_stock(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();
        $saisie = $this->connecterAvec(['demandes.consulter', 'demandes.saisir'], [$this->site]);
        $chef = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'demandes.consulter', 'demandes.approuver'], [$this->site]);
        $direction = Direction::create(['code' => $this->code('ESD'), 'nom' => 'Direction commerciale'])->refresh();
        $d = $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $direction->id, 'demandeur' => 'Mme Itoua',
            'objet' => 'Équipement agence', 'lignes' => [['article_id' => $a->id, 'quantite' => 6]]], $saisie)->assertCreated()->json();
        $this->postJson("/v1/demandes/{$d['id']}/approuver", [], $chef)->assertOk();
        $this->assertEquals([6, 4], [$this->etat($a->id)['reserve'], $this->etat($a->id)['disponible']]);

        // Le stock réservé ne part pas par une sortie ordinaire ni par un transfert
        $this->sortie([['article_id' => $a->id, 'quantite' => 5]])->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_RESERVE')
            ->assertJsonPath('erreur.details.libre', 4);
        $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $this->creerSite()->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 5]]], $this->mag)->assertStatus(400)->assertJsonPath('erreur.code', 'STOCK_RESERVE');
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->assertCreated();          // la part libre, oui

        // Passer outre : seulement avec le droit
        $sansDroit = $this->connecterAvec(['stock.consulter', 'stock.sortie.saisir'], [$this->site]);
        $this->sortie([['article_id' => $a->id, 'quantite' => 4]], ['ignorer_reservations' => true], $sansDroit)->assertForbidden();

        // La demande se sert sur sa propre réservation, qui disparaît
        $this->postJson("/v1/demandes/{$d['id']}/servir", ['lignes' => [['ligne_id' => $d['lignes'][0]['id'], 'quantite' => 6]]], $chef)
            ->assertCreated();
        $this->assertEquals([0, 3], [$this->etat($a->id)['reserve'], $this->etat($a->id)['disponible']]);
    }
}
