<?php

namespace Tests\Feature\Achats;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Ajouts pour l'application web des achats : code fournisseur automatique, auteur d'une demande d'achat. */
class AchatsWebTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_code_fournisseur_automatique_et_auteur_de_la_demande(): void
    {
        $this->preparerStock();
        $acheteur = $this->connecterAvec(['achats.consulter', 'achats.fournisseurs.gerer', 'achats.da.saisir'], [$this->site]);

        $nom = 'Huawei Technologies '.$this->code('F');
        $f = $this->postJson('/v1/achats/fournisseurs', ['nom' => $nom], $acheteur)->assertCreated()->json();
        $this->assertStringStartsWith('HT', $f['code']);
        $code = $this->code('FRN');
        $this->postJson('/v1/achats/fournisseurs', ['nom' => 'Autre', 'code' => $code], $acheteur)->assertCreated()->assertJsonPath('code', $code);

        $da = $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Essai web achats',
            'lignes' => [['article_id' => $this->article()->id, 'quantite' => 3]]], $acheteur)->assertCreated()->json();
        $this->assertNotEmpty($da['saisie_par_id']);
        $liste = $this->getJson('/v1/achats/demandes-achat', $acheteur)->assertOk()->json('elements');
        $this->assertSame($da['saisie_par_id'], collect($liste)->firstWhere('id', $da['id'])['saisie_par_id']);
    }
}
