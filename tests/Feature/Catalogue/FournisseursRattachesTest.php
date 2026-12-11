<?php

namespace Tests\Feature\Catalogue;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Articles, pneus et cartes carburant rattachés à un fournisseur. */
class FournisseursRattachesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_article_pneu_et_carte_rattaches_a_un_fournisseur(): void
    {
        $this->preparerStock();
        $u = $this->connecterAvec(['catalogue.articles.gerer', 'catalogue.referentiels.gerer', 'achats.fournisseurs.gerer',
            'parc.consulter', 'parc.pneus.gerer', 'parc.cartes.gerer'], [$this->site]);
        $nomFournisseur = 'Fournisseur rattaché '.$this->code('F');
        $f = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FR'), 'nom' => $nomFournisseur], 'id');
        $unite = DB::table('catalogue.unites')->where('code', 'U')->value('id');
        $famille = $this->postJson('/v1/catalogue/familles', ['nom' => 'Famille '.$this->code('X')], $u)->assertCreated()->json('id');

        // Article : fournisseur obligatoire à la création, visible dans la fiche et la liste
        $refus = $this->postJson('/v1/catalogue/articles', ['designation' => 'Sans fournisseur', 'unite_id' => $unite, 'famille_id' => $famille], $u)
            ->assertStatus(422)->json('erreur.details');
        $this->assertArrayHasKey('fournisseur_id', $refus);
        $a = $this->postJson('/v1/catalogue/articles', ['designation' => 'Avec fournisseur', 'unite_id' => $unite, 'famille_id' => $famille,
            'fournisseur_id' => $f], $u)->assertCreated()->json();
        $this->assertSame($nomFournisseur, $a['fournisseur']['nom']);
        $liste = $this->getJson("/v1/catalogue/articles?fournisseur_id={$f}", $u)->assertOk()->json('elements');
        $this->assertSame([$a['id']], array_column($liste, 'id'));
        $this->assertSame($nomFournisseur, $liste[0]['fournisseur']['nom']);

        // Import : fournisseur par son nom ; inconnu -> créé ; vide -> avertissement
        $ref1 = $this->code('IMF');
        $ref2 = $this->code('IMG');
        $ref3 = $this->code('IMH');
        $nouveau = 'Nouveau fournisseur '.$this->code('N');
        $csv = "reference;designation;unite;famille;fournisseur\n{$ref1};Un;U;Fam {$ref1};{$nomFournisseur}\n{$ref2};Deux;U;Fam {$ref1};{$nouveau}\n{$ref3};Trois;U;Fam {$ref1};\n";
        $r = $this->post('/v1/imports/articles', ['fichier' => UploadedFile::fake()->createWithContent('a.csv', $csv), 'appliquer' => '1'],
            [...$u, 'Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(3, $r['creees'], json_encode($r['erreurs']));
        $this->assertSame($f, DB::table('catalogue.articles')->where('reference', $ref1)->value('fournisseur_id'));
        $this->assertNotNull(DB::table('achats.fournisseurs')->where('nom', $nouveau)->value('id'));
        $this->assertNull(DB::table('catalogue.articles')->where('reference', $ref3)->value('fournisseur_id'));
        $this->assertStringContainsString('Sans fournisseur', implode(' ', array_column($r['avertissements'], 'message')));
        $sans = $this->getJson("/v1/catalogue/articles?sans_fournisseur=1&recherche={$ref3}", $u)->assertOk()->json('elements');
        $this->assertSame([$ref3], array_column($sans, 'reference'));

        // Pneu : fournisseur obligatoire
        $pneu = ['numero' => $this->code('PN'), 'marque' => 'Michelin', 'dimension' => '265/65R17', 'site_id' => $this->site->id];
        $this->postJson('/v1/parc/pneus', $pneu, $u)->assertStatus(422);
        $this->postJson('/v1/parc/pneus', [...$pneu, 'fournisseur_id' => $f], $u)->assertCreated()->assertJsonPath('fournisseur', $nomFournisseur);

        // Carte : l'émetteur est le fournisseur
        $this->postJson('/v1/parc/cartes', ['numero' => $this->code('K'), 'fournisseur_id' => $f, 'site_id' => $this->site->id], $u)
            ->assertCreated()->assertJsonPath('emetteur', $nomFournisseur)->assertJsonPath('fournisseur_id', $f);
    }
}
