<?php

namespace Tests\Feature\Transport;

use App\Commun\Dates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Matériel confié à un prestataire : agence de fret routier (ex. Océan du Nord) ou compagnie aérienne. */
class TransportExterneTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private function jour(int $decalage = 0): string
    {
        return Dates::aujourdhui()->addDays($decalage)->toDateString();
    }

    public function test_transfert_confie_a_une_agence_de_fret_routier(): void
    {
        $this->preparerStock();
        $arrivee = $this->creerSite();
        $mag = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$this->site, $arrivee]);
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 20]])->assertCreated();
        $base = ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id, 'lignes' => [['article_id' => $a->id, 'quantite' => 5]]];

        // Prestataire sans nom : refusé, rien ne bouge
        $this->postJson('/v1/stock/transferts', [...$base, 'mode_transport' => 'ROUTIER'], $mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'TRANSPORTEUR_OBLIGATOIRE');
        // Arrivée prévue avant le départ : refusée
        $this->postJson('/v1/stock/transferts', [...$base, 'mode_transport' => 'ROUTIER', 'transporteur' => 'Océan du Nord',
            'arrivee_prevue' => $this->jour(-1)], $mag)->assertStatus(400)->assertJsonPath('erreur.code', 'ARRIVEE_AVANT_DEPART');
        $this->assertEquals(20, $this->enStock($a));

        $t = $this->postJson('/v1/stock/transferts', [...$base, 'mode_transport' => 'ROUTIER', 'transporteur' => 'Océan du Nord',
            'numero_suivi' => 'OCN-58231', 'frais_transport' => 15000, 'telephone_transporteur' => '+242 06 600 00 00',
            'lieu_retrait' => 'Agence Océan du Nord de Ouesso', 'arrivee_prevue' => $this->jour(2)], $mag)->assertCreated()->json();
        $this->assertSame(['ROUTIER', 'Transporteur routier', true, 'OCN-58231', 15000.0, 'Agence Océan du Nord de Ouesso'],
            [$t['mode_transport'], $t['libelle_mode_transport'], $t['externe'], $t['numero_suivi'], $t['frais_transport'], $t['lieu_retrait']]);
        $this->assertFalse($t['en_retard']);

        // Recherche par n° de bordereau, filtre « prestataires »
        $trouves = $this->getJson('/v1/stock/transferts?recherche=OCN-58231&mode_transport=EXTERNE', $mag)->assertOk()->json('elements');
        $this->assertSame([$t['id']], array_column($trouves, 'id'));

        // Le transporteur est proposé à la saisie suivante
        $noms = $this->getJson('/v1/stock/transferts/transporteurs?mode_transport=ROUTIER&recherche=ocean', $mag)->assertOk()->json();
        $this->assertSame('Océan du Nord', $noms[0]['nom']);
        $this->assertSame('+242 06 600 00 00', $noms[0]['telephone']);

        // Arrivée prévue dépassée : en retard
        DB::table('stock.transferts')->where('id', $t['id'])->update(['arrivee_prevue' => $this->jour(-1)]);
        $this->assertTrue($this->getJson("/v1/stock/transferts/{$t['id']}", $mag)->assertOk()->json('en_retard'));

        // Le bon d'expédition imprimé mentionne le transporteur
        $this->get("/v1/documents/bons/{$t['bon_expedition_id']}", $mag)->assertOk();

        // Sans mode : nos véhicules, comme avant
        $interne = $this->postJson('/v1/stock/transferts', [...$base, 'transporteur' => 'Logistique', 'chauffeur' => 'Paul'], $mag)->assertCreated()->json();
        $this->assertSame(['INTERNE', false], [$interne['mode_transport'], $interne['externe']]);
    }

    public function test_nivellement_part_par_fret_aerien(): void
    {
        $this->preparerStock();
        $arrivee = $this->creerSite();
        $logistique = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'transport.consulter', 'transport.gerer'], [$this->site, $arrivee]);
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();
        $n = $this->postJson('/v1/transport/nivellements', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'nb_colis' => 2, 'lignes' => [['article_id' => $a->id, 'quantite' => 4]]], $logistique)->assertCreated()->json();

        // Ni mission ni mode : refusé ; mode aérien sans compagnie : refusé
        $this->postJson("/v1/transport/expeditions/{$n['id']}/partir", [], $logistique)->assertStatus(422);
        $this->postJson("/v1/transport/expeditions/{$n['id']}/partir", ['mode_transport' => 'AERIEN'], $logistique)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'TRANSPORTEUR_OBLIGATOIRE');

        $e = $this->postJson("/v1/transport/expeditions/{$n['id']}/partir", ['mode_transport' => 'AERIEN', 'transporteur' => 'Trans Air Congo',
            'numero_suivi' => 'LTA 123-45678901', 'vehicule' => 'TC 341', 'lieu_retrait' => 'Fret aéroport de Pointe-Noire',
            'arrivee_prevue' => $this->jour(1), 'frais_transport' => 85000], $logistique)->assertOk()->json();
        $this->assertSame(['EN_ROUTE', 'AERIEN', 'Trans Air Congo', 'LTA 123-45678901', 'TC 341', null],
            [$e['statut'], $e['mode_transport'], $e['transporteur'], $e['numero_suivi'], $e['immatriculation'], $e['mission']]);

        // Le transfert rattaché reprend le transport
        $t = $this->getJson("/v1/stock/transferts/{$n['transfert_id']}", $logistique)->assertOk()->json();
        $this->assertSame(['AERIEN', 'Trans Air Congo', 'LTA 123-45678901', 'TC 341', 'Fret aéroport de Pointe-Noire'],
            [$t['mode_transport'], $t['transporteur'], $t['numero_suivi'], $t['vehicule'], $t['lieu_retrait']]);

        // Bordereau de livraison imprimable
        $this->get("/v1/documents/expeditions/{$n['id']}", $logistique)->assertOk();
    }
}
