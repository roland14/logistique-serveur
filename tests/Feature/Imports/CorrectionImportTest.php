<?php

namespace Tests\Feature\Imports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Corriger à l'écran les lignes d'un fichier refusé, puis importer les lignes corrigées. */
class CorrectionImportTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_corriger_les_lignes_puis_importer(): void
    {
        $this->preparerStock();
        $gestion = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'stock.entree.saisir'], [$this->site]);
        $a = $this->article();
        $site = $this->site->code;
        $csv = "site;reference;quantite\n{$site};{$a->reference};10\n{$site};INCONNU-XYZ;5\n";

        // Contrôle du fichier : une erreur ligne 3, et le contenu revient pour être corrigé
        $r = $this->post('/v1/imports/stock_initial', ['fichier' => UploadedFile::fake()->createWithContent('stock.csv', $csv), 'appliquer' => '0'],
            [...$gestion, 'Accept' => 'application/json'])->assertOk()->json();
        $this->assertSame(3, $r['erreurs'][0]['ligne']);
        $this->assertSame(['site', 'reference', 'quantite'], $r['contenu']['entetes']);
        $this->assertSame([2, 3], array_column($r['contenu']['lignes'], 'numero'));

        // Correction à l'écran : la ligne 3 prend la bonne référence ; même numéro de ligne dans les messages
        $lignes = $r['contenu']['lignes'];
        $lignes[1]['valeurs']['reference'] = $a->reference;
        $lignes[1]['valeurs']['quantite'] = 'abc';
        $corps = ['nom' => 'stock.csv', 'entetes' => $r['contenu']['entetes'], 'lignes' => $lignes];
        $r2 = $this->postJson('/v1/imports/stock_initial/lignes', [...$corps, 'appliquer' => false], $gestion)->assertOk()->json();
        $this->assertSame(3, $r2['erreurs'][0]['ligne']);

        $lignes[1]['valeurs']['quantite'] = '5';
        $corps['lignes'] = $lignes;
        $this->postJson('/v1/imports/stock_initial/lignes', [...$corps, 'appliquer' => false], $gestion)
            ->assertOk()->assertJsonPath('erreurs', []);
        $this->postJson('/v1/imports/stock_initial/lignes', [...$corps, 'appliquer' => true], $gestion)
            ->assertOk()->assertJsonPath('applique', true)->assertJsonMissingPath('contenu');
        $this->assertEquals(15, $this->enStock($a));

        // Une ligne supprimée à l'écran n'est pas importée ; l'historique ne se corrige pas à l'écran
        $this->postJson('/v1/imports/historique/lignes', [...$corps, 'appliquer' => false], $gestion)->assertStatus(400);
        $this->postJson('/v1/imports/stock_initial/lignes', [...$corps, 'lignes' => []], $gestion)->assertStatus(422);
    }
}
