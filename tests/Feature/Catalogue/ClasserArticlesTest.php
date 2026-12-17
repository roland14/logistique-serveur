<?php

namespace Tests\Feature\Catalogue;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Classer plusieurs articles d'un coup (par exemple en « Outillage », pour qu'ils se prêtent). */
class ClasserArticlesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_classer_en_outillage(): void
    {
        $this->preparerStock();
        $a = $this->article();
        $b = $this->article();
        $gest = $this->connecterAvec(['catalogue.articles.gerer'], [$this->site]);

        $this->postJson('/v1/catalogue/articles/classer', ['ids' => [$a->id, $b->id], 'type_article' => 'OUTILLAGE'], $this->mag)->assertForbidden();
        $this->postJson('/v1/catalogue/articles/classer', ['ids' => [$a->id, $b->id], 'type_article' => 'OUTILLAGE'], $gest)
            ->assertOk()->assertJsonPath('modifies', 2);
        $this->assertSame(['OUTILLAGE'], DB::table('catalogue.articles')->whereIn('id', [$a->id, $b->id])->distinct()->pluck('type_article')->all());
        // Déjà classés : rien à changer
        $this->postJson('/v1/catalogue/articles/classer', ['ids' => [$a->id], 'type_article' => 'OUTILLAGE'], $gest)->assertJsonPath('modifies', 0);
    }
}
