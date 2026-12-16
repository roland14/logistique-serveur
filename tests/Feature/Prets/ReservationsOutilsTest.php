<?php

namespace Tests\Feature\Prets;

use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Réservation d'outils, disponibilité sur la fiche article, outillage dans les seuils et la recherche. */
class ReservationsOutilsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $gest;

    private function agent(string $nom): string
    {
        $direction = Direction::create(['code' => $this->code('DT'), 'nom' => 'Direction essai'])->refresh();
        $id = (string) Str::uuid();
        DB::table('socle.demandeurs')->insert(['id' => $id, 'nom' => $nom, 'matricule' => $this->code('M'), 'direction_id' => $direction->id]);

        return $id;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->gest = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'prets.consulter', 'prets.gerer'], [$this->site]);
    }

    public function test_reserver_une_soudeuse_puis_la_preter(): void
    {
        $paul = $this->agent('Paul Okemba');
        $aimee = $this->agent('Aimée Ngouabi');
        $soudeuse = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'OUTILLAGE']);
        $n = 'SD'.$this->code('');
        $this->entree([['article_id' => $soudeuse->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]])->assertCreated();
        $demain = now()->addDay()->toDateString();
        $dans3 = now()->addDays(3)->toDateString();

        // Aimée réserve la soudeuse n° 1 de demain à dans 3 jours ; la même soudeuse ne se réserve pas deux fois
        $r = $this->postJson('/v1/prets/reservations', ['site_id' => $this->site->id, 'article_id' => $soudeuse->id, 'numero_serie' => "{$n}1",
            'demandeur_id' => $aimee, 'du' => $demain, 'au' => $dans3, 'motif' => 'Raccordement Ouenzé'], $this->gest)->assertCreated()->json();
        $this->assertSame([], $r['avertissements']);
        $this->assertSame('A_VENIR', $r['reservation']['moment']);
        $this->postJson('/v1/prets/reservations', ['site_id' => $this->site->id, 'article_id' => $soudeuse->id, 'numero_serie' => "{$n}1",
            'demandeur_id' => $paul, 'du' => $dans3, 'au' => $dans3, 'motif' => 'Autre'], $this->gest)->assertStatus(409);

        // Paul veut l'emporter jusqu'à après-demain : conflit avec la réservation d'Aimée ; il peut prendre la n° 2
        $pret = ['site_id' => $this->site->id, 'demandeur_id' => $paul, 'motif' => 'Dépannage', 'retour_prevu' => $dans3];
        $this->postJson('/v1/prets', [...$pret, 'lignes' => [['article_id' => $soudeuse->id, 'series' => ["{$n}1"]]]], $this->gest)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'MATERIEL_RESERVE');
        $this->postJson('/v1/prets', [...$pret, 'lignes' => [['article_id' => $soudeuse->id, 'series' => ["{$n}2"]]]], $this->gest)->assertCreated();

        // Disponibilité sur la fiche de l'article
        $dispo = $this->getJson("/v1/prets/outils/{$soudeuse->id}", $this->mag)->assertOk()->json();
        $this->assertEquals(1, $dispo['totaux']['magasin']);
        $this->assertEquals(1, $dispo['totaux']['chez_agents']);
        $this->assertSame(['DISPONIBLE', 'CHEZ_AGENT'], array_column($dispo['series'], 'etat'));
        $this->assertCount(1, $dispo['reservations']);

        // Aimée vient la chercher : le prêt honore sa réservation
        $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'demandeur_id' => $aimee, 'motif' => 'Raccordement Ouenzé',
            'retour_prevu' => $dans3, 'lignes' => [['article_id' => $soudeuse->id, 'series' => ["{$n}1"]]]], $this->gest)->assertCreated();
        $this->assertSame('HONOREE', DB::table('prets.reservations')->where('id', $r['reservation']['id'])->value('statut'));
        $this->assertSame([], $this->getJson("/v1/prets/reservations?site_id={$this->site->id}", $this->gest)->assertOk()->json());
    }

    public function test_outillage_dans_les_seuils_et_la_recherche(): void
    {
        $paul = $this->agent('Paul Okemba');
        $mot = 'reflecto'.strtolower($this->code(''));
        $otdr = $this->article('U', ['type_article' => 'OUTILLAGE', 'designation' => 'Réflectomètre', 'texte_recherche' => "{$mot} outil"]);
        $this->entree([['article_id' => $otdr->id, 'quantite' => 2]])->assertCreated();
        $this->putJson('/v1/stock/seuils', ['site_id' => $this->site->id, 'article_id' => $otdr->id, 'minimum' => 2, 'maximum' => 3], $this->gest)
            ->assertOk();
        $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'demandeur_id' => $paul, 'motif' => 'Mesures', 'retour_prevu' => now()->addDay()->toDateString(),
            'lignes' => [['article_id' => $otdr->id, 'quantite' => 2]]], $this->gest)->assertCreated();

        // Les deux sont chez Paul : rien à racheter
        $etat = \App\Modules\Stock\Services\Seuils::etat($this->site->id, [$otdr->id])[0];
        $this->assertEquals(2, $etat['en_pret']);
        $this->assertTrue($etat['rupture']);
        $this->assertFalse($etat['a_commander']);

        // Recherche « d'abord l'outillage »
        $conso = $this->article('U', ['designation' => 'Réflectomètre jetable', 'texte_recherche' => "{$mot} aaa consommable"]);
        $choix = $this->getJson("/v1/catalogue/articles/choix?recherche={$mot}&d_abord=OUTILLAGE&taille=50", $this->gest)
            ->assertOk()->json('elements');
        $this->assertSame('OUTILLAGE', $choix[0]['type_article']);
        $this->assertContains($conso->id, array_column($choix, 'id'));
    }
}
