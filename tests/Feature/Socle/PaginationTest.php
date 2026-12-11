<?php

namespace Tests\Feature\Socle;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Listes paginées en une seule requête SQL (total par « count(*) over () »). */
class PaginationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_total_et_pages_en_une_requete(): void
    {
        $this->preparerStock();
        $u = $this->connecterAvec(['achats.consulter', 'achats.fournisseurs.gerer'], [$this->site]);
        $marque = $this->code('PAG');
        foreach (range(1, 5) as $i) {
            $this->postJson('/v1/achats/fournisseurs', ['nom' => "{$marque} fournisseur {$i}", 'code' => "{$marque}{$i}"], $u)->assertCreated();
        }

        DB::enableQueryLog();
        $p1 = $this->getJson("/v1/achats/fournisseurs?recherche={$marque}&taille=2&page=1", $u)->assertOk()->json();
        $requetes = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'achats') && str_contains($q['query'], 'fournisseurs'));
        DB::disableQueryLog();
        $this->assertSame(5, $p1['total']);
        $this->assertCount(2, $p1['elements']);
        $this->assertCount(1, $requetes, 'Une seule requête SQL pour la liste et son total');
        $this->assertArrayNotHasKey('__total_pagination', $p1['elements'][0]);

        $p3 = $this->getJson("/v1/achats/fournisseurs?recherche={$marque}&taille=2&page=3", $u)->assertOk()->json();
        $this->assertSame(5, $p3['total']);
        $this->assertCount(1, $p3['elements']);

        // Au-delà de la dernière page : liste vide, total juste
        $p9 = $this->getJson("/v1/achats/fournisseurs?recherche={$marque}&taille=2&page=9", $u)->assertOk()->json();
        $this->assertSame(5, $p9['total']);
        $this->assertSame([], $p9['elements']);

        // Liste vide
        $this->getJson('/v1/achats/fournisseurs?recherche=ZZZ-AUCUN-'.$marque, $u)->assertOk()->assertJsonPath('total', 0)->assertJsonPath('elements', []);
    }
}
