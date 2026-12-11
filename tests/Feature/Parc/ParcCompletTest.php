<?php

namespace Tests\Feature\Parc;

use App\Commun\Dates;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Parc complet : cartes carburant et rapprochement, sinistres, pneus, réservations des véhicules de pool. */
class ParcCompletTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private const DROITS = ['parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir', 'parc.entretiens.gerer', 'parc.cartes.gerer',
        'parc.sinistres.gerer', 'parc.pneus.gerer', 'parc.reservations.demander', 'parc.reservations.gerer'];

    private array $parc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->parc = $this->connecterAvec(self::DROITS, [$this->site]);
    }

    private function jour(int $decalage = 0): string
    {
        return Dates::aujourdhui()->addDays($decalage)->toDateString();
    }

    /** Véhicule de 60 L à 10 000 km, assurance et visite technique valides. */
    private function vehicule(): array
    {
        $v = $this->postJson('/v1/parc/vehicules', ['immatriculation' => 'ess '.$this->code(''), 'site_id' => $this->site->id,
            'marque' => 'Toyota', 'modele' => 'Hilux', 'type_vehicule' => 'PICKUP', 'kilometrage' => 10000, 'capacite_reservoir' => 60],
            $this->parc)->assertCreated()->json();
        foreach (['ASSURANCE', 'VISITE_TECHNIQUE'] as $type) {
            $this->postJson("/v1/parc/vehicules/{$v['id']}/documents", ['type_document' => $type, 'numero' => 'D-'.$this->code(''),
                'date_debut' => $this->jour(-100), 'date_expiration' => $this->jour(200)], $this->parc)->assertCreated();
        }

        return $v;
    }

    private function chauffeur(): array
    {
        return $this->postJson('/v1/parc/chauffeurs', ['matricule' => $this->code('CH'), 'nom' => 'Paul Nkounkou', 'site_id' => $this->site->id,
            'numero_permis' => 'P-1', 'date_expiration_permis' => $this->jour(500)], $this->parc)->assertCreated()->json();
    }

    private function statut(array $v): string
    {
        return $this->getJson("/v1/parc/vehicules/{$v['id']}", $this->parc)->assertOk()->json('statut');
    }

    private function plein(array $v, int $km, float $litres, float $montant, ?string $carte): TestResponse
    {
        return $this->postJson('/v1/parc/pleins', ['vehicule_id' => $v['id'], 'kilometrage' => $km, 'litres' => $litres, 'montant' => $montant,
            'carte_id' => $carte, 'station' => 'Total Mpila'], $this->parc);
    }

    public function test_cartes_carburant_et_rapprochement_du_releve(): void
    {
        $v1 = $this->vehicule();
        $v2 = $this->vehicule();
        $carte = $this->postJson('/v1/parc/cartes', ['numero' => 'tc '.$this->code(''), 'emetteur' => 'TotalEnergies', 'site_id' => $this->site->id,
            'vehicule_id' => $v1['id'], 'plafond_mensuel' => 50000], $this->parc)->assertCreated()->json();
        $this->assertSame(['ACTIVE', $v1['immatriculation']], [$carte['statut'], $carte['immatriculation']]);

        $this->plein($v2, 10100, 20, 15000, $carte['id'])->assertStatus(400)->assertJsonPath('erreur.code', 'CARTE_AUTRE_VEHICULE');
        $p1 = $this->plein($v1, 10100, 20, 15000, $carte['id'])->assertCreated()->json();
        $this->assertSame($carte['id'], $p1['carte_id']);
        $p2 = $this->plein($v1, 10500, 40, 40000, $carte['id'])->assertCreated()->json();
        $this->assertTrue($p2['suspect']);                                       // 55 000 sur le mois pour un plafond de 50 000
        $this->assertNotEmpty(array_filter($p2['anomalies'], fn ($a) => str_contains($a, 'Plafond mensuel')));

        // Relevé du pétrolier : une transaction correspond au premier plein, une autre n'a jamais été déclarée
        $releve = ['transactions' => [
            ['date' => $this->jour(), 'montant' => 15000, 'litres' => 20, 'station' => 'Total Mpila', 'reference' => 'TX-1'],
            ['date' => $this->jour(), 'montant' => 30000, 'litres' => 40, 'station' => 'Total Bacongo', 'reference' => 'TX-2'],
        ]];
        $this->postJson("/v1/parc/cartes/{$carte['id']}/releve", $releve, $this->parc)->assertCreated()->assertJsonPath('nouvelles', 2);
        $this->postJson("/v1/parc/cartes/{$carte['id']}/releve", $releve, $this->parc)->assertCreated()
            ->assertJsonPath('nouvelles', 0)->assertJsonPath('deja_importees', 2);

        $r = $this->getJson("/v1/parc/cartes/{$carte['id']}/rapprochement?du={$this->jour(-1)}&au={$this->jour()}", $this->parc)->assertOk()->json();
        $this->assertFalse($r['conforme']);
        $this->assertSame([$p1['id']], array_column(array_column($r['rapprochees'], 'plein'), 'id'));
        $this->assertSame(['TX-2'], array_column($r['transactions_sans_plein'], 'reference'));   // payé, jamais déclaré
        $this->assertSame([$p2['id']], array_column($r['pleins_sans_transaction'], 'id'));
        $this->assertEquals(45000, $r['total_releve']);

        $this->patchJson("/v1/parc/cartes/{$carte['id']}", ['statut' => 'BLOQUEE'], $this->parc)->assertOk();
        $this->plein($v1, 10900, 20, 15000, $carte['id'])->assertStatus(400)->assertJsonPath('erreur.code', 'CARTE_INACTIVE');
    }

    public function test_sinistre_immobilise_suivi_et_cloture(): void
    {
        $v = $this->vehicule();
        $ch = $this->chauffeur();
        $s = $this->postJson('/v1/parc/sinistres', ['vehicule_id' => $v['id'], 'chauffeur_id' => $ch['id'], 'type_sinistre' => 'ACCIDENT',
            'survenu_le' => now()->subHours(3)->toIso8601String(), 'lieu' => 'Avenue de la Paix', 'description' => 'Choc arrière à un feu rouge',
            'blesses' => true, 'tiers_implique' => true, 'tiers' => 'Taxi BZ-1234', 'immobilise' => true], $this->parc)->assertCreated()->json();
        $this->assertStringStartsWith("SIN-{$this->site->code}-", $s['numero']);
        $this->assertSame(['DECLARE', 'IMMOBILISE'], [$s['statut'], $this->statut($v)]);
        $this->postJson('/v1/parc/missions', ['vehicule_id' => $v['id'], 'chauffeur_id' => $ch['id'], 'objet' => 'Livraison',
            'destination' => 'Kintélé'], $this->parc)->assertStatus(400)->assertJsonPath('erreur.code', 'VEHICULE_INDISPONIBLE');

        $suivi = $this->patchJson("/v1/parc/sinistres/{$s['id']}", ['statut' => 'EN_EXPERTISE', 'declare_assurance_le' => $this->jour(),
            'dossier_assurance' => 'NSIA-2026-889', 'franchise' => 100000, 'responsabilite' => 'TIERS'], $this->parc)->assertOk()->json();
        $this->assertSame(['EN_EXPERTISE', 'NSIA-2026-889', 'TIERS'], [$suivi['statut'], $suivi['dossier_assurance'], $suivi['responsabilite']]);
        $this->patchJson("/v1/parc/sinistres/{$s['id']}", ['statut' => 'CLOS'], $this->parc)->assertStatus(422);

        $clos = $this->postJson("/v1/parc/sinistres/{$s['id']}/clore", ['conclusion' => 'Réparé aux frais de l\'assureur du tiers',
            'montant_indemnise' => 850000], $this->parc)->assertOk()->json();
        $this->assertSame('CLOS', $clos['statut']);
        $this->assertEquals(850000, $clos['montant_indemnise']);
        $this->assertSame('DISPONIBLE', $this->statut($v));
        $this->patchJson("/v1/parc/sinistres/{$s['id']}", ['franchise' => 0], $this->parc)->assertStatus(400)->assertJsonPath('erreur.code', 'SINISTRE_CLOS');

        // Vol : immobilisé d'office ; perte totale : réformé, ses cartes carburant bloquées
        $vole = $this->vehicule();
        $carte = $this->postJson('/v1/parc/cartes', ['numero' => 'tc '.$this->code(''), 'emetteur' => 'Puma', 'site_id' => $this->site->id,
            'vehicule_id' => $vole['id']], $this->parc)->json();
        $vol = $this->postJson('/v1/parc/sinistres', ['vehicule_id' => $vole['id'], 'type_sinistre' => 'VOL',
            'survenu_le' => now()->subDay()->toIso8601String(), 'lieu' => 'Parking du siège', 'description' => 'Véhicule volé dans la nuit'],
            $this->parc)->assertCreated()->json();
        $this->assertTrue($vol['immobilise']);
        $this->postJson("/v1/parc/sinistres/{$vol['id']}/clore", ['conclusion' => 'Non retrouvé, indemnisé', 'reformer' => true], $this->parc)->assertOk();
        $this->assertSame('REFORME', $this->statut($vole));
        $this->assertSame('BLOQUEE', DB::table('parc.cartes_carburant')->where('id', $carte['id'])->value('statut'));
    }

    public function test_pneus_montage_demontage_et_cout_au_kilometre(): void
    {
        $v = $this->vehicule();
        $fournisseur = $this->fournisseurEssai();
        $pneu = fn (string $n) => $this->postJson('/v1/parc/pneus', ['numero' => $n.$this->code(''), 'marque' => 'Michelin',
            'dimension' => '265/65 R17', 'site_id' => $this->site->id, 'cout' => 100000, 'fournisseur_id' => $fournisseur], $this->parc)->assertCreated()->json();
        $a = $pneu('PA');
        $b = $pneu('PB');

        $this->postJson("/v1/parc/pneus/{$a['id']}/monter", ['vehicule_id' => $v['id'], 'position' => 'AVG'], $this->parc)->assertOk();
        $this->postJson("/v1/parc/pneus/{$b['id']}/monter", ['vehicule_id' => $v['id'], 'position' => 'AVG'], $this->parc)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'POSITION_OCCUPEE');
        $positions = $this->postJson("/v1/parc/pneus/{$b['id']}/monter", ['vehicule_id' => $v['id'], 'position' => 'AVD', 'profondeur_mm' => 8],
            $this->parc)->assertOk()->json('positions');
        $this->assertEqualsCanonicalizing(['AVG', 'AVD'], array_keys($positions));
        $this->postJson("/v1/parc/pneus/{$a['id']}/monter", ['vehicule_id' => $v['id'], 'position' => 'ARG'], $this->parc)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'PNEU_DEJA_MONTE');

        $this->postJson("/v1/parc/pneus/{$a['id']}/demonter", ['kilometrage' => 12000, 'profondeur_mm' => 3, 'motif' => 'Permutation'], $this->parc)->assertOk();
        $liste = collect($this->getJson("/v1/parc/pneus?site_id={$this->site->id}", $this->parc)->assertOk()->json())->keyBy('id');
        $this->assertEquals(['EN_STOCK', 2000, 50], [$liste[$a['id']]['statut'], $liste[$a['id']]['km_parcourus'], $liste[$a['id']]['cout_km']]);
        $this->assertSame(2000, $liste[$b['id']]['km_parcourus']);                  // encore monté : compteur du véhicule - montage

        $this->postJson("/v1/parc/pneus/{$b['id']}/demonter", ['motif' => 'Usé', 'reformer' => true], $this->parc)->assertOk();
        $this->postJson("/v1/parc/pneus/{$a['id']}/reformer", ['motif' => 'Flanc entaillé'], $this->parc)->assertOk();
        $this->postJson("/v1/parc/pneus/{$a['id']}/monter", ['vehicule_id' => $v['id'], 'position' => 'AVG'], $this->parc)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'PNEU_REFORME');
        $this->assertSame(3, DB::table('parc.pneus_mouvements')->where('pneu_id', $a['id'])->count());   // montage, démontage, réforme
    }

    public function test_reservation_d_un_vehicule_de_pool(): void
    {
        $agent = $this->connecterAvec(['parc.reservations.demander'], [$this->site]);
        $v1 = $this->vehicule();
        $v2 = $this->vehicule();
        $ch = $this->chauffeur();
        $demain = Carbon::tomorrow('Africa/Brazzaville');
        $creneau = fn (int $de, int $a) => ['debut' => $demain->copy()->setTime($de, 0)->toIso8601String(), 'fin' => $demain->copy()->setTime($a, 0)->toIso8601String()];
        $demander = fn (int $de, int $a) => $this->postJson('/v1/parc/reservations', ['site_id' => $this->site->id, 'motif' => 'Visite de chantier',
            'destination' => 'Kintélé', 'passagers' => 3, ...$creneau($de, $a)], $agent)->assertCreated()->json();

        $r1 = $demander(8, 12);
        $this->assertSame('DEMANDEE', $r1['statut']);
        $libres = $this->getJson('/v1/parc/vehicules-disponibles?'.http_build_query(['site_id' => $this->site->id, ...$creneau(8, 12)]), $agent)
            ->assertOk()->json();
        $this->assertContains($v1['id'], array_column($libres, 'id'));

        $this->postJson("/v1/parc/reservations/{$r1['id']}/confirmer", ['vehicule_id' => $v1['id'], 'chauffeur_id' => $ch['id']], $agent)->assertForbidden();
        $this->postJson("/v1/parc/reservations/{$r1['id']}/confirmer", ['vehicule_id' => $v1['id'], 'chauffeur_id' => $ch['id']], $this->parc)
            ->assertOk()->assertJsonPath('statut', 'CONFIRMEE');
        $this->assertContains('RESERVATION_CONFIRMEE', array_column($this->getJson('/v1/notifications', $agent)->json('elements'), 'type'));

        // Le même véhicule ne sert pas deux fois sur le même créneau
        $r2 = $demander(10, 14);
        $this->postJson("/v1/parc/reservations/{$r2['id']}/confirmer", ['vehicule_id' => $v1['id']], $this->parc)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'VEHICULE_DEJA_RESERVE');
        $this->postJson("/v1/parc/reservations/{$r2['id']}/confirmer", ['vehicule_id' => $v2['id'], 'chauffeur_id' => $ch['id']], $this->parc)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'CHAUFFEUR_DEJA_RESERVE');
        $this->postJson("/v1/parc/reservations/{$r2['id']}/confirmer", ['vehicule_id' => $v2['id']], $this->parc)->assertOk();
        $libres = $this->getJson('/v1/parc/vehicules-disponibles?'.http_build_query(['site_id' => $this->site->id, ...$creneau(9, 11)]), $agent)->json();
        $this->assertNotContains($v1['id'], array_column($libres, 'id'));
        $this->assertNotContains($v2['id'], array_column($libres, 'id'));

        // Départ : la réservation devient une mission
        $parti = $this->postJson("/v1/parc/reservations/{$r1['id']}/demarrer", [], $this->parc)->assertCreated()->json();
        $this->assertSame('UTILISEE', $parti['statut']);
        $this->assertStringStartsWith("MIS-{$this->site->code}-", $parti['mission']);
        $this->assertSame('EN_MISSION', $this->statut($v1));

        // Le demandeur annule la sienne ; une réservation close ne bouge plus
        $this->postJson("/v1/parc/reservations/{$r2['id']}/annuler", [], $agent)->assertOk()->assertJsonPath('statut', 'ANNULEE');
        $this->postJson("/v1/parc/reservations/{$r2['id']}/annuler", [], $agent)->assertStatus(400);
        $this->assertCount(2, $this->getJson('/v1/parc/reservations?miennes=1', $agent)->assertOk()->json());
    }

    /** Fournisseur d'essai : un article et un pneu doivent maintenant en avoir un. */
    private function fournisseurEssai(): string
    {
        return DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FE'), 'nom' => 'Fournisseur essai'], 'id');
    }
}
