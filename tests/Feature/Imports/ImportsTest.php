<?php

namespace Tests\Feature\Imports;

use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Famille;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Import Excel / CSV : modèles, simulation, tout ou rien, éléments déjà présents ignorés, stock initial. */
class ImportsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $importeur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->importeur = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'catalogue.articles.gerer', 'catalogue.referentiels.gerer',
            'achats.fournisseurs.gerer', 'achats.consulter', 'parc.vehicules.gerer', 'parc.consulter'], [$this->site]);
    }

    private function importer(string $type, string $contenu, bool $appliquer, string $nom = 'donnees.csv'): TestResponse
    {
        return $this->post("/v1/imports/{$type}", ['fichier' => UploadedFile::fake()->createWithContent($nom, $contenu),
            'appliquer' => $appliquer ? '1' : '0'], [...$this->importeur, 'Accept' => 'application/json']);
    }

    public function test_modele_a_telecharger(): void
    {
        $r = $this->get('/v1/imports/articles/modele', $this->importeur)->assertOk();
        $this->assertStringContainsString('reference;designation (*);unite;famille;sous_famille', $r->getContent());
        $this->get('/v1/imports/inconnu/modele', [...$this->importeur, 'Accept' => 'application/json'])->assertNotFound();
    }

    public function test_familles_puis_articles_simulation_et_tout_ou_rien(): void
    {
        $f = $this->code('ESF');
        $familles = "Code;Nom;Parent\n{$f}-SF;Sous-famille essai;{$f}\n{$f};Famille essai;\n";
        $simulation = $this->importer('familles', $familles, false)->assertOk()->json();
        $this->assertSame([2, false, []], [$simulation['creees'], $simulation['applique'], $simulation['erreurs']]);
        $this->assertFalse(Famille::where('code', $f)->exists());                        // simulation : rien d'enregistré

        $this->importer('familles', $familles, true)->assertOk()->assertJsonPath('applique', true);
        $this->assertSame(Famille::where('code', $f)->value('id'), Famille::where('code', "{$f}-SF")->value('parent_id'));
        $this->importer('familles', $familles, true)->assertOk()->assertJsonPath('ignorees', 2);

        // Une erreur (suivi non permis, ligne 4) : rien n'est enregistré, même les lignes correctes
        $r1 = $this->code('ESA');
        $r2 = $this->code('ESA');
        $articles = "Référence;Désignation;Unité;Famille;Suivi;Anciens codes\n"
            ."{$r1};Câble « essai »;M;{$f}-SF;;OLD-{$r1}|OLD2-{$r1}\n{$r2};ONT essai;U;{$f};série;\n"
            ."{$this->code('ESA')};Article faux;U;;inconnu;\n";
        $erreur = $this->importer('articles', $articles, true)->assertOk()->json();
        $this->assertFalse($erreur['applique']);
        $this->assertSame([4], array_column($erreur['erreurs'], 'ligne'));
        $this->assertFalse(Article::where('reference', $r1)->exists());

        $corrige = implode("\n", array_slice(explode("\n", $articles), 0, 3))."\n";
        $this->importer('articles', $corrige, true)->assertOk()->assertJsonPath('creees', 2)->assertJsonPath('applique', true);
        $this->assertSame('SERIE', Article::where('reference', $r2)->value('mode_suivi'));
        $this->getJson("/v1/catalogue/articles/par-code/OLD2-{$r1}", $this->importeur)->assertOk()->assertJsonPath('article.reference', $r1);
    }

    public function test_stock_initial_avec_series_lots_et_prix(): void
    {
        $simple = $this->article();
        $ont = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $lot = $this->article('U', ['mode_suivi' => 'LOT', 'perissable' => true]);
        $n = $this->code('SN');
        $site = $this->site->code;
        $csv = "site;reference;quantite;emplacement;lot;date_peremption;numero_serie;prix_unitaire\n"
            ."{$site};{$simple->reference};10;;;;;500\n"
            ."{$site};{$ont->reference};1;;;;{$n}1;45 000\n"
            ."{$site};{$ont->reference};1;;;;{$n}2;45 000\n"
            ."{$site};{$lot->reference};4;GENERAL;L-77;31/12/2030;;\n";

        $this->importer('stock_initial', "site;reference;quantite\nSITE-INCONNU;{$simple->reference};1\n", true)
            ->assertOk()->assertJsonPath('applique', false)->assertJsonPath('erreurs.0.ligne', 2);
        $r = $this->importer('stock_initial', $csv, true)->assertOk()->json();
        $this->assertTrue($r['applique'], json_encode($r['erreurs']));
        $this->assertCount(1, $r['bons']);
        $this->assertStringStartsWith("BE-{$site}-", $r['bons'][0]['numero']);

        $this->assertEquals([10, 2, 4], [$this->enStock($simple), $this->enStock($ont), $this->enStock($lot)]);
        $etat = collect($this->getJson("/v1/stock/etat?site_id={$this->site->id}", $this->mag)->json('elements'))->keyBy('article_id');
        $this->assertEquals([500, 45000], [$etat[$simple->id]['cump'], $etat[$ont->id]['cump']]);
        $bon = $this->getJson('/v1/stock/bons?type_piece=BE&site_id='.$this->site->id, $this->mag)->json('elements.0');
        $this->assertSame('STOCK_INITIAL', $bon['nature']);
    }

    public function test_fournisseurs_et_vehicules(): void
    {
        $code = $this->code('ESF');
        $this->importer('fournisseurs', "Code;Raison sociale;Téléphone;E-mail;Délai\n{$code};Fournisseur importé;+242 06 1;ventes@exemple.cg;21\n"
            ."{$this->code('ESF')};Mauvais mail;;pas-un-mail;\n", true)
            ->assertOk()->assertJsonPath('applique', false)->assertJsonPath('erreurs.0.ligne', 3);
        $this->importer('fournisseurs', "Code;Raison sociale;Téléphone;E-mail;Délai\n{$code};Fournisseur importé;+242 06 1;ventes@exemple.cg;21\n", true)
            ->assertOk()->assertJsonPath('creees', 1);
        $this->assertSame(1, $this->getJson("/v1/achats/fournisseurs?recherche={$code}", $this->importeur)->json('total'));

        $immat = 'ESS '.$this->code('');
        $this->importer('vehicules', "Immatriculation;Site;Marque;Modèle;Type;Carburant;Kilométrage;Mise en service\n"
            ."{$immat};{$this->site->code};Toyota;Land Cruiser;VL;gasoil;45 000;15/01/2022\n", true)->assertOk()->assertJsonPath('creees', 1);
        $v = $this->getJson("/v1/parc/vehicules?recherche=".urlencode($immat), $this->importeur)->json('elements.0');
        $this->assertSame([45000, 'DIESEL', '2022-01-15'], [$v['kilometrage'], $v['energie'], $v['date_mise_service']]);
    }

    public function test_fichier_excel_et_colonnes_manquantes(): void
    {
        $this->importer('fournisseurs', "Nom\nSans code\n", true)->assertStatus(400)->assertJsonPath('erreur.code', 'COLONNES_MANQUANTES');
        if (! class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('Extension PHP « zip » absente : lecture Excel non testée.');
        }
        $code = $this->code('ESX');
        $chemin = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive();
        $zip->open($chemin, \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="F" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<si><t>Code</t></si><si><t>Nom</t></si><si><t>Fournisseur Excel</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'
            .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
            ."<row r=\"2\"><c r=\"A2\" t=\"inlineStr\"><is><t>{$code}</t></is></c><c r=\"B2\" t=\"s\"><v>2</v></c></row>"
            .'</sheetData></worksheet>');
        $zip->close();

        $this->importer('fournisseurs', file_get_contents($chemin), true, 'fournisseurs.xlsx')->assertOk()->assertJsonPath('creees', 1);
        @unlink($chemin);
        $this->assertSame(1, $this->getJson("/v1/achats/fournisseurs?recherche={$code}", $this->importeur)->json('total'));
    }
}
