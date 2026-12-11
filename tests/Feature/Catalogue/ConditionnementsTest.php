<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Models\Article;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Conditionnements : cartons et tourets, saisie « 10 cartons », lecture des codes-barres de carton, achats, étiquettes, import. */
class ConditionnementsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $gestion;

    private Article $ont;

    private array $carton;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->gestion = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'catalogue.articles.gerer', 'achats.consulter',
            'achats.commandes.saisir', 'achats.fournisseurs.gerer', 'achats.prix.voir'], [$this->site]);
        $this->ont = $this->article();
        $this->carton = $this->conditionner($this->ont, ['code' => 'carton', 'quantite' => 12, 'code_barres' => '0'.$this->chiffres(13),
            'libelle' => 'Carton de 12 ONT', 'par_defaut' => true])->assertCreated()->json('conditionnements.0');
    }

    private function chiffres(int $n): string
    {
        return substr(str_pad((string) random_int(0, PHP_INT_MAX), 19, '7'), 0, $n);
    }

    private function conditionner(Article $a, array $d)
    {
        return $this->postJson("/v1/catalogue/articles/{$a->id}/conditionnements", $d, $this->gestion);
    }

    public function test_regles_et_lecture_des_codes_barres(): void
    {
        $this->assertSame(['CARTON', 12, 'CARTON de 12 U', true], [$this->carton['code'], (int) $this->carton['quantite'],
            $this->carton['texte'], $this->carton['par_defaut']]);
        $this->conditionner($this->ont, ['code' => 'CARTON', 'quantite' => 24])->assertStatus(409)
            ->assertJsonPath('erreur.code', 'CONDITIONNEMENT_EXISTANT');
        $this->conditionner($this->ont, ['code' => 'UNITE', 'quantite' => 1])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'CONDITIONNEMENT_INUTILE');
        $this->conditionner($this->ont, ['code' => 'LOT', 'quantite' => 5, 'code_barres' => $this->ont->reference])->assertStatus(409)
            ->assertJsonPath('erreur.code', 'CODE_DEJA_UTILISE');
        $this->patchJson("/v1/catalogue/conditionnements/{$this->carton['id']}", ['quantite' => 24], $this->gestion)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CONTENU_FIGE');

        // Une lecture du carton = l'article et 12 unités ; nos propres étiquettes portent « RÉFÉRENCE*CODE »
        $lu = $this->getJson("/v1/catalogue/articles/par-code/{$this->carton['code_barres']}", $this->gestion)->assertOk()->json();
        $this->assertSame([$this->ont->id, 'CONDITIONNEMENT', $this->carton['id']], [$lu['article']['id'], $lu['correspondance'],
            $lu['conditionnement']['id']]);
        $this->assertEquals(12, $lu['quantite']);
        $palette = $this->conditionner($this->ont, ['code' => 'PALETTE', 'quantite' => 480])->assertCreated()->json('conditionnements.0');
        $this->assertSame("{$this->ont->reference}*PALETTE", $palette['code_etiquette']);
        $this->getJson('/v1/catalogue/articles/par-code/'.rawurlencode($palette['code_etiquette']), $this->gestion)->assertOk()
            ->assertJsonPath('conditionnement.id', $palette['id'])->assertJsonPath('quantite', 480);
        // L'article ordinaire se lit toujours comme avant (une unité)
        $this->getJson("/v1/catalogue/articles/par-code/{$this->ont->reference}", $this->gestion)->assertOk()
            ->assertJsonPath('correspondance', 'REFERENCE')->assertJsonPath('quantite', 1);

        // Le contenu est figé en base aussi
        $this->expectException(QueryException::class);
        DB::table('catalogue.conditionnements')->where('id', $this->carton['id'])->update(['quantite' => 6]);
    }

    public function test_entree_et_sortie_par_carton(): void
    {
        $this->entree([['conditionnement_id' => $this->carton['id'], 'nombre' => 10]])->assertCreated();
        $this->assertEquals(120, $this->enStock($this->ont));
        $this->sortie([['conditionnement_id' => $this->carton['id'], 'nombre' => 2], ['article_id' => $this->ont->id, 'quantite' => 5]])
            ->assertCreated();
        $this->assertEquals(91, $this->enStock($this->ont));

        $dispo = $this->getJson("/v1/stock/disponible?article_id={$this->ont->id}&site_id={$this->site->id}", $this->mag)->assertOk()->json();
        $this->assertSame('7 CARTON + 7 U', $dispo['sites'][0]['disponible_en_conditionnements']);

        $this->entree([['conditionnement_id' => $this->carton['id'], 'nombre' => 1, 'quantite' => 12]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'QUANTITE_EN_DOUBLE');
        $this->entree([['conditionnement_id' => $this->carton['id'], 'nombre' => 0]])->assertStatus(400)->assertJsonPath('erreur.code', 'NOMBRE_INVALIDE');
        $autre = $this->article();
        $this->entree([['article_id' => $autre->id, 'conditionnement_id' => $this->carton['id'], 'nombre' => 1]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'CONDITIONNEMENT_AUTRE_ARTICLE');
        // Un carton désactivé ne se saisit plus
        $this->patchJson("/v1/catalogue/conditionnements/{$this->carton['id']}", ['actif' => false], $this->gestion)->assertOk()
            ->assertJsonPath('par_defaut', false);
        $this->entree([['conditionnement_id' => $this->carton['id'], 'nombre' => 1]])->assertStatus(400)
            ->assertJsonPath('erreur.code', 'CONDITIONNEMENT_INACTIF');
    }

    public function test_commande_et_reception_par_carton(): void
    {
        $four = $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('esf'), 'nom' => 'Huawei Congo'], $this->gestion)->json();
        $bc = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $four['id'], 'objet' => 'ONT',
            'lignes' => [['conditionnement_id' => $this->carton['id'], 'nombre' => 5, 'prix_unitaire' => 1000]]], $this->gestion)
            ->assertCreated()->json();
        $ligne = $bc['lignes'][0];
        $this->assertEquals([60, 5, 12, 'CARTON', 60000], [$ligne['quantite'], $ligne['nombre_conditionnements'],
            $ligne['quantite_par_conditionnement'], $ligne['conditionnement'], $bc['montant']]);

        $valideur = $this->connecterAvec(['achats.consulter', 'achats.commandes.valider', 'achats.prix.voir'], [$this->site]);
        $this->postJson("/v1/achats/commandes/{$bc['id']}/valider", [], $valideur)->assertOk();
        $autre = $this->article();
        $sac = $this->conditionner($autre, ['code' => 'SAC', 'quantite' => 50])->json('conditionnements.0');
        $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-1',
            'lignes' => [['ligne_id' => $ligne['id'], 'conditionnement_id' => $sac['id'], 'nombre' => 1]]], $this->gestion)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CONDITIONNEMENT_AUTRE_ARTICLE');
        $recu = $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-1',
            'lignes' => [['ligne_id' => $ligne['id'], 'conditionnement_id' => $this->carton['id'], 'nombre' => 2]]], $this->gestion)
            ->assertCreated()->json();
        $this->assertEquals(36, $recu['lignes'][0]['reste_a_recevoir']);
        $this->assertEquals(24, $this->enStock($this->ont));

        // Étiquettes de cartons : le code-barres imprimé est celui du carton
        $pdf = $this->get("/v1/documents/etiquettes/conditionnements?conditionnement_ids[]={$this->carton['id']}&copies=2",
            [...$this->gestion, 'Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());
    }

    public function test_import_des_conditionnements(): void
    {
        $touret = $this->article('M');
        $csv = "Référence;Code;Contenu;Libellé;EAN;Par défaut\n{$touret->reference};touret;2 000;Touret de 2 km;;oui\n"
            ."{$this->ont->reference};CARTON;12;;;\nINCONNU-XYZ;BOITE;10;;;\n";
        $envoyer = fn (bool $appliquer) => $this->post('/v1/imports/conditionnements', ['fichier' => UploadedFile::fake()->createWithContent('c.csv', $csv),
            'appliquer' => $appliquer ? '1' : '0'], [...$this->gestion, 'Accept' => 'application/json'])->assertOk()->json();

        $r = $envoyer(true);
        $this->assertFalse($r['applique']);                              // une ligne en erreur : rien n'est enregistré
        $this->assertSame([4], array_column($r['erreurs'], 'ligne'));
        $this->assertSame(1, $r['ignorees']);                            // le carton existe déjà

        $csv = str_replace("INCONNU-XYZ;BOITE;10;;;\n", '', $csv);
        $r = $envoyer(true);
        $this->assertTrue($r['applique']);
        $k = DB::table('catalogue.conditionnements')->where('article_id', $touret->id)->first();
        $this->assertSame(['TOURET', 2000.0, true], [$k->code, (float) $k->quantite, (bool) $k->par_defaut]);
    }
}
