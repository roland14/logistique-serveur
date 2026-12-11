<?php

namespace Tests\Feature\Equipements;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Code proposé pour un nouveau lieu d'installation (W07), puis lieu créé avec ce code. */
class CodeLieuTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_code_de_lieu_propose_et_libre(): void
    {
        $this->preparerStock();
        $gestion = $this->connecterAvec(['equipements.consulter', 'equipements.lieux.gerer'], [$this->site]);
        $code = $this->getJson('/v1/codes/proposition?type=lieu&nom='.urlencode('Pylône Mfilou Nord'), $gestion)->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^PMN\d{2,}$/', $code);
        $this->postJson('/v1/equipements/lieux', ['code' => $code, 'nom' => 'Pylône Mfilou Nord', 'type_lieu' => 'SITE_TECHNIQUE',
            'site_id' => $this->site->id], $gestion)->assertCreated()->assertJsonPath('code', $code);
        $suivant = $this->getJson('/v1/codes/proposition?type=lieu&nom='.urlencode('Pylône Mfilou Nord'), $gestion)->assertOk()->json('code');
        $this->assertNotSame($code, $suivant);
    }
}
