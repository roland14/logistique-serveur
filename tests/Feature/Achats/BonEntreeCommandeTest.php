<?php

namespace Tests\Feature\Achats;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Bon d'entrée issu d'une commande : quantité commandée, déjà reçue, reçue par ce bon, reste à recevoir. */
class BonEntreeCommandeTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_le_bon_d_entree_montre_commande_recu_et_reste(): void
    {
        $this->preparerStock();
        $resp = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'achats.consulter', 'achats.commandes.saisir', 'achats.commandes.valider'],
            [$this->site]);
        $f = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FB'), 'nom' => 'Fournisseur BE essai'], 'id');
        $cable = $this->article();
        $ont = $this->article();

        // Bon du service achats (déjà validé) : 100 câbles, 10 ONT — il s'enregistre avec ses lignes
        $bc = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $f, 'objet' => 'Réappro',
            'externe' => true, 'numero_achats' => 'ACH-'.$this->code(''), 'lignes' => [
                ['article_id' => $cable->id, 'quantite' => 100, 'prix_unitaire' => 500],
                ['article_id' => $ont->id, 'quantite' => 10, 'prix_unitaire' => 45000]]], $resp)->assertCreated()->json();
        $this->assertSame('VALIDEE', $bc['statut']);
        $ligne = fn (string $articleId) => DB::table('achats.lignes')->where('commande_id', $bc['id'])->where('article_id', $articleId)->value('id');

        // 1re livraison : 60 câbles
        $r1 = $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-1',
            'lignes' => [['ligne_id' => $ligne($cable->id), 'quantite' => 60]]], $resp)->assertSuccessful()->json();
        $b1 = $this->getJson("/v1/stock/bons/{$r1['bon_entree_id']}", $resp)->assertOk()->json('suivi_commande');
        $this->assertSame($bc['numero'], $b1['commande']);
        $this->assertFalse($b1['solde']);
        $c1 = collect($b1['lignes'])->firstWhere('article_id', $cable->id);
        $this->assertEquals([100, 0, 60, 40], [$c1['commande'], $c1['deja_recu'], $c1['recu'], $c1['reste']]);

        // 2e livraison : le reste des câbles et les 10 ONT — commande soldée
        $r2 = $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-2', 'lignes' => [
            ['ligne_id' => $ligne($cable->id), 'quantite' => 40], ['ligne_id' => $ligne($ont->id), 'quantite' => 10]]], $resp)
            ->assertSuccessful()->json();
        $b2 = $this->getJson("/v1/stock/bons/{$r2['bon_entree_id']}", $resp)->assertOk()->json('suivi_commande');
        $c2 = collect($b2['lignes'])->firstWhere('article_id', $cable->id);
        $this->assertEquals([100, 60, 40, 0], [$c2['commande'], $c2['deja_recu'], $c2['recu'], $c2['reste']]);
        $this->assertTrue($b2['solde']);

        // Le 1er bon garde ses chiffres (ce qui était reçu avant lui) ; le PDF se génère
        $this->assertEquals(0, collect($this->getJson("/v1/stock/bons/{$r1['bon_entree_id']}", $resp)->json('suivi_commande.lignes'))
            ->firstWhere('article_id', $cable->id)['deja_recu']);
        $this->get("/v1/documents/bons/{$r2['bon_entree_id']}", $resp)->assertOk();

        // Bon d'entrée sans commande : pas de suivi
        $e = $this->entree([['article_id' => $cable->id, 'quantite' => 5]])->assertCreated()->json();
        $this->assertNull($this->getJson("/v1/stock/bons/{$e['id']}", $resp)->json('suivi_commande'));
    }
}
