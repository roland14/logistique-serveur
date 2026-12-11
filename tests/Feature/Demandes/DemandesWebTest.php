<?php

namespace Tests\Feature\Demandes;

use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Application web : un agent qui saisit des demandes suit les siennes, sans voir celles des autres. */
class DemandesWebTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_on_voit_ses_demandes_sans_le_droit_de_consulter(): void
    {
        $this->preparerStock();
        $agent = $this->connecterAvec(['demandes.saisir'], [$this->site]);
        $collegue = $this->connecterAvec(['demandes.saisir'], [$this->site]);
        $chef = $this->connecterAvec(['demandes.consulter', 'demandes.approuver'], [$this->site]);
        $direction = Direction::create(['code' => $this->code('DWB'), 'nom' => 'Direction essai web'])->refresh();
        $a = $this->article();

        $d = $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $direction->id, 'demandeur' => 'M. Agent',
            'objet' => 'Essai suivi web', 'lignes' => [['article_id' => $a->id, 'quantite' => 3]]], $agent)->assertCreated()->json();
        $this->assertNotEmpty($d['saisie_par_id']);

        // L'agent voit sa demande (liste et détail)
        $liste = $this->getJson('/v1/demandes?miennes=1', $agent)->assertOk()->json();
        $this->assertSame([$d['id']], array_column($liste['elements'], 'id'));
        $this->getJson("/v1/demandes/{$d['id']}", $agent)->assertOk()->assertJsonPath('numero', $d['numero']);

        // Un collègue qui ne fait que saisir ne la voit pas
        $this->assertNotContains($d['id'], array_column($this->getJson('/v1/demandes', $collegue)->assertOk()->json('elements'), 'id'));
        $this->getJson("/v1/demandes/{$d['id']}", $collegue)->assertNotFound();

        // Le chef la voit, et « miennes » ne lui renvoie pas celle de l'agent
        $this->assertContains($d['id'], array_column($this->getJson("/v1/demandes?site_id={$this->site->id}", $chef)->json('elements'), 'id'));
        $this->assertNotContains($d['id'], array_column($this->getJson('/v1/demandes?miennes=1', $chef)->json('elements'), 'id'));

        // Sans aucun droit sur les demandes : refus
        $this->getJson('/v1/demandes', $this->connecterAvec(['stock.consulter'], [$this->site]))->assertForbidden();
    }
}
