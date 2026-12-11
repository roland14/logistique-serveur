<?php

namespace Tests\Feature\Catalogue;

use App\Commun\Texte;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Champ « Chercher un article » : une seule requête, mêmes règles que la liste, articles actifs seulement. */
class ChoixArticlesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_recherche_rapide_en_une_requete(): void
    {
        $this->preparerStock();
        $texte = fn (string $d) => ['designation' => $d, 'texte_recherche' => Texte::pourRecherche($d)];
        $a = $this->article('U', $texte('Câble fibre optique Zéphyr 12 brins'));
        $this->article('U', $texte('Jarretière Zéphyr'));
        $this->article('U', [...$texte('Câble Zéphyr ancien modèle'), 'actif' => false]);

        DB::enableQueryLog();
        $r = $this->getJson('/v1/catalogue/articles/choix?recherche='.urlencode('zephyr cable'), $this->mag)->assertOk()->json();
        $requetes = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'catalogue.articles'))->count();
        DB::disableQueryLog();

        $this->assertSame([$a->id], array_column($r['elements'], 'id'));
        $this->assertSame('U', $r['elements'][0]['unite']['code']);
        $this->assertSame(1, $requetes, 'une seule requête sur les articles');
        $this->getJson('/v1/catalogue/articles/choix', $this->mag)->assertUnprocessable();
    }
}
