<?php

namespace Tests\Feature\Achats;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Plusieurs fournisseurs par article (un principal), liens tenus à jour par les bons de commande et les réceptions. */
class ArticlesFournisseursTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_liens_crees_et_mis_a_jour_par_les_documents(): void
    {
        $this->preparerStock();
        $redacteur = $this->connecterAvec(['achats.consulter', 'achats.commandes.saisir', 'stock.consulter'], [$this->site]);
        $valideur = $this->connecterAvec(['achats.consulter', 'achats.commandes.valider', 'achats.fournisseurs.gerer',
            'catalogue.articles.gerer', 'stock.consulter'], [$this->site]);
        $magasin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'achats.consulter'], [$this->site]);
        $f1 = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('F1'), 'nom' => 'Huawei essai'], 'id');
        $f2 = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('F2'), 'nom' => 'Télécom Services essai'], 'id');
        $a1 = $this->article();
        $a2 = $this->article();

        // a1 : principal F1 ; puis F2 en second, avec sa référence (reconnue au scan)
        $this->postJson("/v1/catalogue/articles/{$a1->id}/fournisseurs", ['fournisseur_id' => $f1], $valideur)->assertCreated()
            ->assertJsonPath('principal', true);
        $refF2 = $this->code('TS');
        $lienF2 = $this->postJson("/v1/catalogue/articles/{$a1->id}/fournisseurs", ['fournisseur_id' => $f2, 'reference_fournisseur' => $refF2,
            'dernier_prix' => 900], $valideur)->assertCreated()->assertJsonPath('principal', false)->json();
        $this->assertSame($f1, DB::table('catalogue.articles')->where('id', $a1->id)->value('fournisseur_id'));
        $this->getJson('/v1/catalogue/articles/par-code/'.$refF2, $magasin)->assertOk()->assertJsonPath('article.id', $a1->id);

        // Bon de commande chez F2 : a2 n'y a jamais été acheté -> signalé, puis lié à la validation
        $bc = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $f2, 'objet' => 'Essai liens',
            'lignes' => [['article_id' => $a1->id, 'quantite' => 10, 'prix_unitaire' => 1000], ['article_id' => $a2->id, 'quantite' => 5, 'prix_unitaire' => 250]]],
            $redacteur)->assertCreated()->json();
        $this->assertSame([$a2->id], $bc['articles_nouveaux_chez_fournisseur']);
        $this->postJson("/v1/achats/commandes/{$bc['id']}/valider", [], $valideur)->assertOk()->assertJsonPath('liens_crees', 1);
        $this->assertSame($f2, DB::table('catalogue.articles')->where('id', $a2->id)->value('fournisseur_id'), 'a2 sans fournisseur prend F2');

        // Réception : dernier prix et dernière livraison chez F2 ; le bon d'entrée garde le fournisseur
        $ligne = collect($bc['lignes'])->firstWhere('article_id', $a1->id)['id'];
        $r = $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-LIENS', 'lignes' => [['ligne_id' => $ligne, 'quantite' => 10]]],
            $magasin)->assertCreated()->json();
        $lien = DB::table('achats.articles_fournisseurs')->where('id', $lienF2['id'])->first();
        $this->assertEquals(1000, (float) $lien->dernier_prix);
        $this->assertNotNull($lien->derniere_livraison);
        $this->assertSame($f2, DB::table('stock.pieces')->where('id', $r['bon_entree_id'])->value('fournisseur_id'));

        // Articles de F2 (pour le bon de commande) : a1 et a2
        $deF2 = $this->getJson("/v1/achats/fournisseurs/{$f2}/articles", $redacteur)->assertOk()->json();
        $this->assertEqualsCanonicalizing([$a1->id, $a2->id], array_column($deF2, 'article_id'));

        // F2 devient principal de a1 ; puis on retire ce lien : F1 redevient principal
        $this->patchJson("/v1/achats/articles-fournisseurs/{$lienF2['id']}", ['principal' => true], $valideur)->assertOk();
        $this->assertSame($f2, DB::table('catalogue.articles')->where('id', $a1->id)->value('fournisseur_id'));
        $this->deleteJson("/v1/achats/articles-fournisseurs/{$lienF2['id']}", [], $valideur)->assertNoContent();
        $this->assertSame($f1, DB::table('catalogue.articles')->where('id', $a1->id)->value('fournisseur_id'));
        $this->assertSame(1, DB::table('achats.articles_fournisseurs')->where('article_id', $a1->id)->where('principal', true)->count());

        // Entrée directe avec un fournisseur choisi dans la liste
        $be = $this->entree([['article_id' => $a2->id, 'quantite' => 1]], ['fournisseur_id' => $f1], $magasin)->assertCreated()->json();
        $this->assertSame('Huawei essai', $be['fournisseur']);
        $this->assertSame($f1, $be['fournisseur_id']);

        // Sans droit de gestion : pas de modification des liens
        $this->postJson("/v1/catalogue/articles/{$a1->id}/fournisseurs", ['fournisseur_id' => $f2], $redacteur)->assertForbidden();
    }
}
