<?php

namespace Tests\Feature\Transport;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Transport : expéditions de bons du stock, départ en tournée avec une mission du parc, livraison, échec, replanification. */
class TransportTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $transport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->transport = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'transport.consulter', 'transport.gerer',
            'parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir'], [$this->site]);
    }

    private function jour(int $decalage = 0): string
    {
        return Dates::aujourdhui()->addDays($decalage)->toDateString();
    }

    /** Mission ouverte : véhicule en règle et chauffeur. */
    private function mission(): array
    {
        $v = $this->postJson('/v1/parc/vehicules', ['immatriculation' => 'ESS '.$this->code(''), 'site_id' => $this->site->id, 'marque' => 'Isuzu',
            'type_vehicule' => 'CAMION'], $this->transport)->assertCreated()->json();
        foreach (['ASSURANCE', 'VISITE_TECHNIQUE'] as $type) {
            $this->postJson("/v1/parc/vehicules/{$v['id']}/documents", ['type_document' => $type, 'date_expiration' => $this->jour(100)], $this->transport)
                ->assertCreated();
        }
        $ch = $this->postJson('/v1/parc/chauffeurs', ['matricule' => $this->code('CH'), 'nom' => 'Paul Nkounkou', 'site_id' => $this->site->id],
            $this->transport)->assertCreated()->json();

        return $this->postJson('/v1/parc/missions', ['vehicule_id' => $v['id'], 'chauffeur_id' => $ch['id'], 'objet' => 'Tournée de livraison',
            'destination' => 'Chantiers sud'], $this->transport)->assertCreated()->json();
    }

    /** Bon de sortie valide du site d'essai. */
    private function bonDeSortie(): array
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();

        return $this->sortie([['article_id' => $a->id, 'quantite' => 3]], ['beneficiaire' => 'Chantier Mfilou'])->assertCreated()->json();
    }

    private function expedier(array $champs, ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/transport/expeditions', ['site_id' => $this->site->id, 'type_destination' => 'CHANTIER',
            'destination' => 'Chantier fibre Mfilou', 'contact' => 'Chef de chantier', 'date_prevue' => $this->jour(1), ...$champs],
            $entetes ?? $this->transport);
    }

    private function action(string $id, string $action, array $corps = []): TestResponse
    {
        return $this->postJson("/v1/transport/expeditions/{$id}/{$action}", $corps, $this->transport);
    }

    public function test_tournee_complete_jusqu_a_la_livraison(): void
    {
        $bs = $this->bonDeSortie();
        $e = $this->expedier(['piece_ids' => [$bs['id']], 'nb_colis' => 2])->assertCreated()->json();
        $this->assertStringStartsWith("EXP-{$this->site->code}-", $e['numero']);
        $this->assertSame(['PREPAREE', 1], [$e['statut'], $e['nb_bons']]);

        // Un bon ne voyage qu'une fois
        $this->expedier(['piece_ids' => [$bs['id']]])->assertStatus(409)->assertJsonPath('erreur.code', 'BON_DEJA_EXPEDIE');
        $this->action($e['id'], 'livrer', ['receptionnaire' => 'M. Ibara'])->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');

        $m = $this->mission();
        $parti = $this->action($e['id'], 'partir', ['mission_id' => $m['id']])->assertOk()->json();
        $this->assertSame(['EN_ROUTE', $m['numero']], [$parti['statut'], $parti['mission']]);
        $this->assertNotNull($parti['immatriculation']);
        $this->assertSame(1, $this->getJson("/v1/transport/expeditions?mission_id={$m['id']}", $this->transport)->json('total'));

        $livre = $this->action($e['id'], 'livrer', ['receptionnaire' => 'M. Ibara, chef de chantier', 'observations' => 'Un carton humide'])
            ->assertOk()->json();
        $this->assertSame(['LIVREE', 'M. Ibara, chef de chantier'], [$livre['statut'], $livre['receptionnaire']]);
        $this->assertSame(['CREATION', 'DEPART', 'LIVRAISON'], array_column($livre['historique'], 'action'));

        try {
            DB::transaction(fn () => DB::table('transport.expeditions')->where('id', $e['id'])->update(['receptionnaire' => 'Autre']));
            $this->fail('Une expédition livrée ne doit plus changer.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_echec_replanification_et_annulation(): void
    {
        $bs = $this->bonDeSortie();
        $e = $this->expedier(['piece_ids' => [$bs['id']]])->json();
        $m = $this->mission();
        $this->action($e['id'], 'partir', ['mission_id' => $m['id']])->assertOk();
        $this->action($e['id'], 'echec', ['motif' => 'Chantier fermé, personne pour réceptionner'])->assertOk()->assertJsonPath('statut', 'ECHEC');

        $this->action($e['id'], 'replanifier', ['date_prevue' => $this->jour(-1)])->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_PASSEE');
        $re = $this->action($e['id'], 'replanifier', ['date_prevue' => $this->jour(2)])->assertOk()->json();
        $this->assertSame(['PREPAREE', null], [$re['statut'], $re['mission']]);

        $this->action($e['id'], 'annuler', ['motif' => 'Le chantier vient chercher lui-même'])->assertOk()->assertJsonPath('statut', 'ANNULEE');
        // Expédition annulée : le bon peut repartir dans une autre
        $this->expedier(['piece_ids' => [$bs['id']]])->assertCreated();
    }

    public function test_controles_des_bons_et_des_destinations(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();
        $bs = $this->sortie([['article_id' => $a->id, 'quantite' => 1]])->json();
        $be = $this->getJson("/v1/stock/bons?type_piece=BE&site_id={$this->site->id}", $this->mag)->json('elements.0');

        $this->expedier(['piece_ids' => [$be['id']]])->assertStatus(400)->assertJsonPath('erreur.code', 'BON_NON_TRANSPORTABLE');
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->expedier(['piece_ids' => [$bs['id']]])->assertStatus(400)->assertJsonPath('erreur.code', 'BON_ANNULE');
        $this->expedier(['date_prevue' => $this->jour(-1)])->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_PASSEE');

        // Transfert : il voyage vers son site d'arrivée, et ce site voit l'expédition qui lui arrive
        $arrivee = $this->creerSite();
        $t = $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 2]]], $this->mag)->assertCreated()->json();
        $bt = DB::table('stock.pieces')->where('numero', $t['numero'])->value('id');
        $this->expedier(['type_destination' => 'SITE', 'site_destination_id' => $this->creerSite()->id, 'piece_ids' => [$bt]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DESTINATION_DIFFERENTE');
        $e = $this->expedier(['type_destination' => 'SITE', 'site_destination_id' => $arrivee->id, 'destination' => null, 'piece_ids' => [$bt]])
            ->assertCreated()->json();
        $this->assertSame($arrivee->nom, $e['destination']);
        $chezEux = $this->connecterAvec(['transport.consulter'], [$arrivee]);
        $this->getJson("/v1/transport/expeditions/{$e['id']}", $chezEux)->assertOk();

        // Partir sans mission ouverte : refusé
        $this->action($e['id'], 'partir', ['mission_id' => '00000000-0000-0000-0000-000000000001'])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'MISSION_NON_OUVERTE');
    }

    public function test_retards(): void
    {
        $bs = $this->bonDeSortie();
        $e = $this->expedier(['piece_ids' => [$bs['id']]])->json();
        DB::table('transport.expeditions')->where('id', $e['id'])->update(['date_prevue' => $this->jour(-2)]);
        $retards = $this->getJson("/v1/transport/expeditions?en_retard=1&site_id={$this->site->id}", $this->transport)->json('elements');
        $this->assertSame([$e['numero']], array_column($retards, 'numero'));
        $this->assertTrue($retards[0]['en_retard']);
    }
}
