<?php

namespace Tests\Feature\Imports;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Import d'articles avec « mettre à jour les articles existants » (reprise de l'ancienne application en plusieurs passes). */
class ImportsMiseAJourTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $importeur;

    private string $famille;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->importeur = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'catalogue.articles.gerer', 'catalogue.referentiels.gerer'], [$this->site]);
        $this->famille = 'Famille MAJ '.$this->code('F');      // chaque article est rangé dans une sous-famille (GÉNÉRAL ici)
    }

    private function importer(string $contenu, bool $appliquer, bool $mettreAJour): TestResponse
    {
        return $this->post('/v1/imports/articles', ['fichier' => UploadedFile::fake()->createWithContent('articles.csv', $contenu),
            'appliquer' => $appliquer ? '1' : '0', 'mettre_a_jour' => $mettreAJour ? '1' : '0'],
            [...$this->importeur, 'Accept' => 'application/json']);
    }

    public function test_les_articles_existants_sont_ignores_ou_mis_a_jour(): void
    {
        $ref = $this->code('MAJ');
        $this->importer("reference;designation;unite;famille;marque\n{$ref};Ancien libellé;U;{$this->famille};\n", true, false)
            ->assertOk()->assertJsonPath('creees', 1)->assertJsonPath('applique', true);

        // Sans l'option : ignoré, rien ne change
        $this->importer("reference;designation;unite;famille;marque\n{$ref};Nouveau libellé;U;{$this->famille};Huawei\n", true, false)
            ->assertOk()->assertJsonPath('ignorees', 1)->assertJsonPath('modifiees', 0);
        $this->assertSame('Ancien libellé', DB::table('catalogue.articles')->where('reference', $ref)->value('designation'));

        // Simulation avec l'option : compté comme modifié, mais rien d'enregistré
        $this->importer("reference;designation;unite;famille;marque;anciens_codes\n{$ref};Nouveau libellé;U;{$this->famille};Huawei;OLD-{$ref}\n", false, true)
            ->assertOk()->assertJsonPath('modifiees', 1)->assertJsonPath('applique', false);
        $this->assertSame('Ancien libellé', DB::table('catalogue.articles')->where('reference', $ref)->value('designation'));

        // Application : libellé, marque et ancien code mis à jour ; une colonne vide ne change rien
        $this->importer("reference;designation;unite;famille;marque;anciens_codes\n{$ref};Nouveau libellé;U;{$this->famille};Huawei;OLD-{$ref}\n", true, true)
            ->assertOk()->assertJsonPath('modifiees', 1)->assertJsonPath('applique', true);
        $article = DB::table('catalogue.articles')->where('reference', $ref)->first();
        $this->assertSame('Nouveau libellé', $article->designation);
        $this->assertSame('Huawei', $article->marque);
        $this->assertTrue(DB::table('catalogue.codes_articles')->where('article_id', $article->id)->where('code', "OLD-{$ref}")->exists());

        $this->importer("reference;designation;unite;famille;marque\n{$ref};Nouveau libellé;U;{$this->famille};\n", true, true)->assertOk()->assertJsonPath('modifiees', 1);
        $this->assertSame('Huawei', DB::table('catalogue.articles')->where('reference', $ref)->value('marque'));

        // Valeur non permise : erreur sur la ligne, rien d'appliqué
        $this->importer("reference;designation;unite;famille;suivi\n{$ref};Nouveau libellé;U;{$this->famille};inconnu\n", true, true)
            ->assertOk()->assertJsonPath('applique', false)->assertJsonPath('erreurs.0.ligne', 2);
    }
}
