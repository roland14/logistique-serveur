<?php

namespace Tests\Feature\Organisation;

use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Directions -> départements -> services ; demandeurs rattachés (direction, département, localité) ; demandes qui les reprennent. */
class OrganisationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_organisation_et_demande_rattachee(): void
    {
        $this->preparerStock();
        $admin = $this->connecterAvec(['referentiels.directions.gerer'], [$this->site]);
        $agent = $this->connecterAvec(['demandes.saisir'], [$this->site]);
        $direction = Direction::create(['code' => $this->code('DOR'), 'nom' => 'Direction technique essai'])->refresh();
        $localite = DB::table('socle.localites')->insertGetId(['code' => $this->code('LOC'), 'nom' => 'Oyo essai'], 'id');

        // Direction : son siège
        $this->patchJson("/v1/organisation/directions/{$direction->id}", ['localite_id' => $localite], $admin)->assertOk()
            ->assertJsonPath('localite', 'Oyo essai');

        // Département (code proposé, localité reprise de la direction) puis service
        $dep = $this->postJson('/v1/organisation/departements', ['direction_id' => $direction->id, 'nom' => 'Réseaux et transmissions'], $admin)
            ->assertCreated()->json();
        $this->assertStringStartsWith('RT', $dep['code']);
        $this->assertSame($localite, $dep['localite_id']);
        $service = $this->postJson('/v1/organisation/departements', ['direction_id' => $direction->id, 'parent_id' => $dep['id'],
            'nom' => 'Fibre optique'], $admin)->assertCreated()->json();
        $this->assertSame('Réseaux et transmissions › Fibre optique', $service['libelle']);
        $this->postJson('/v1/organisation/departements', ['direction_id' => $direction->id, 'parent_id' => $service['id'], 'nom' => 'Trop profond'], $admin)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'NIVEAU_MAXIMUM');

        $arbre = collect($this->getJson('/v1/organisation/arbre', $agent)->assertOk()->json())->firstWhere('id', $direction->id);
        $this->assertSame('Fibre optique', $arbre['departements'][0]['services'][0]['nom']);

        // Demandeur : localité reprise du service
        $matricule = $this->code('M');
        $x = $this->postJson('/v1/organisation/demandeurs', ['nom' => 'Paul Okemba', 'matricule' => $matricule, 'direction_id' => $direction->id,
            'departement_id' => $service['id'], 'fonction' => 'Technicien'], $admin)->assertCreated()->json();
        $this->assertSame('Oyo essai', $x['localite']);
        $this->assertSame('Réseaux et transmissions › Fibre optique', $x['departement_libelle']);
        $this->postJson('/v1/organisation/demandeurs', ['nom' => 'Doublon', 'matricule' => $matricule, 'direction_id' => $direction->id], $admin)
            ->assertStatus(409);
        // Recherche par département : les agents de ses services aussi
        $liste = $this->getJson("/v1/organisation/demandeurs?departement_id={$dep['id']}", $agent)->assertOk()->json('elements');
        $this->assertSame([$x['id']], array_column($liste, 'id'));
        // Un service d'une autre direction est refusé
        $autre = Direction::create(['code' => $this->code('DAU'), 'nom' => 'Autre direction'])->refresh();
        $this->patchJson("/v1/organisation/demandeurs/{$x['id']}", ['direction_id' => $autre->id], $admin)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEPARTEMENT_AUTRE_DIRECTION');

        // Demande : le demandeur choisi donne direction, service et localité
        $d = $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'demandeur_id' => $x['id'], 'objet' => 'Essai rattachement',
            'lignes' => [['article_id' => $this->article()->id, 'quantite' => 2]]], $agent)->assertCreated()->json();
        $this->assertSame($direction->id, $d['direction_id']);
        $this->assertSame('Paul Okemba', $d['demandeur']);
        $this->assertSame('Réseaux et transmissions › Fibre optique', $d['service']);
        $this->assertSame($x['id'], $d['demandeur_id']);
        $this->assertSame('Oyo essai', $d['localite']);

        // Sans demandeur de la liste : comme avant (nom libre)
        $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $direction->id, 'demandeur' => 'M. Visiteur',
            'objet' => 'Essai nom libre', 'lignes' => [['article_id' => $this->article()->id, 'quantite' => 1]]], $agent)
            ->assertCreated()->assertJsonPath('demandeur_id', null);
    }
}
