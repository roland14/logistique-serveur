<?php

namespace Tests\Feature\Parc;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Parc auto : véhicules, documents, chauffeurs, missions, carburant (pleins suspects), entretiens, alertes. */
class ParcTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private const DROITS_PARC = ['parc.consulter', 'parc.vehicules.gerer', 'parc.missions.saisir', 'parc.entretiens.gerer'];

    private array $gestionnaire;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->gestionnaire = $this->connecterAvec([...self::DROITS_PARC, 'stock.sortie.saisir', 'stock.consulter'], [$this->site]);
    }

    private function jour(int $decalage): string
    {
        return Dates::aujourdhui()->addDays($decalage)->toDateString();
    }

    /** Véhicule de 60 L, 10 000 km, avec assurance et visite technique valides (sauf si $documents = false). */
    private function vehicule(bool $documents = true, int $expireDans = 200): array
    {
        $v = $this->postJson('/v1/parc/vehicules', ['immatriculation' => 'ess '.$this->code(''), 'site_id' => $this->site->id,
            'marque' => 'Toyota', 'modele' => 'Hilux', 'type_vehicule' => 'PICKUP', 'kilometrage' => 10000, 'capacite_reservoir' => 60],
            $this->gestionnaire)->assertCreated()->json();
        if ($documents) {
            foreach (['ASSURANCE', 'VISITE_TECHNIQUE'] as $type) {
                $this->document($v['id'], $type, $expireDans)->assertCreated();
            }
        }

        return $v;
    }

    private function document(string $vehiculeId, string $type, int $expireDans): TestResponse
    {
        return $this->postJson("/v1/parc/vehicules/{$vehiculeId}/documents", ['type_document' => $type, 'numero' => 'D-'.$this->code(''),
            'date_debut' => $this->jour(-100), 'date_expiration' => $this->jour($expireDans)], $this->gestionnaire);
    }

    private function chauffeur(?int $permisExpireDans = 500): array
    {
        return $this->postJson('/v1/parc/chauffeurs', ['matricule' => $this->code('CH'), 'nom' => 'Jean Mabiala', 'site_id' => $this->site->id,
            'numero_permis' => 'P-123', 'categories_permis' => 'B,C', 'date_expiration_permis' => $permisExpireDans === null ? null : $this->jour($permisExpireDans)],
            $this->gestionnaire)->assertCreated()->json();
    }

    private function mission(array $v, array $ch, array $champs = []): TestResponse
    {
        return $this->postJson('/v1/parc/missions', ['vehicule_id' => $v['id'], 'chauffeur_id' => $ch['id'], 'objet' => 'Livraison matériel',
            'destination' => 'Pointe-Noire', ...$champs], $this->gestionnaire);
    }

    private function plein(array $v, int $km, float $litres, int $jour, float $prix = 650): TestResponse
    {
        return $this->postJson('/v1/parc/pleins', ['vehicule_id' => $v['id'], 'kilometrage' => $km, 'litres' => $litres,
            'montant' => round($litres * $prix, 2), 'date_plein' => $this->jour($jour), 'station' => 'Total Mpila'], $this->gestionnaire);
    }

    public function test_vehicule_et_documents_obligatoires_pour_partir(): void
    {
        $v = $this->vehicule(documents: false);
        $ch = $this->chauffeur();
        $this->assertSame('DISPONIBLE', $v['statut']);
        $this->assertCount(2, $v['documents_manquants']);
        $this->postJson('/v1/parc/vehicules', ['immatriculation' => strtolower($v['immatriculation']), 'site_id' => $this->site->id,
            'marque' => 'Toyota'], $this->gestionnaire)->assertStatus(409)->assertJsonPath('erreur.code', 'VEHICULE_EXISTANT');

        $this->mission($v, $ch)->assertStatus(400)->assertJsonPath('erreur.code', 'DOCUMENTS_NON_VALIDES');
        $this->document($v['id'], 'ASSURANCE', 100)->assertCreated()->assertJsonPath('valide', true);
        $this->document($v['id'], 'VISITE_TECHNIQUE', -1)->assertCreated()->assertJsonPath('valide', false);
        $this->mission($v, $ch)->assertStatus(400)->assertJsonPath('erreur.code', 'DOCUMENTS_NON_VALIDES');
        $this->document($v['id'], 'VISITE_TECHNIQUE', 180)->assertCreated();          // renouvelée
        $this->mission($v, $ch)->assertCreated();

        $ailleurs = $this->connecterAvec(self::DROITS_PARC, [$this->creerSite()]);
        $this->getJson("/v1/parc/vehicules/{$v['id']}", $ailleurs)->assertNotFound();
    }

    public function test_mission_aller_retour_et_kilometrage(): void
    {
        $v = $this->vehicule();
        $v2 = $this->vehicule();
        $ch = $this->chauffeur();
        $m = $this->mission($v, $ch)->assertCreated()->json();
        $this->assertStringStartsWith("MIS-{$this->site->code}-", $m['numero']);
        $this->assertSame(10000, $m['km_depart']);
        $this->assertSame('EN_MISSION', $this->getJson("/v1/parc/vehicules/{$v['id']}", $this->gestionnaire)->json('statut'));

        $this->mission($v, $this->chauffeur())->assertStatus(400)->assertJsonPath('erreur.code', 'VEHICULE_INDISPONIBLE');
        $this->mission($v2, $ch)->assertStatus(400)->assertJsonPath('erreur.code', 'CHAUFFEUR_EN_MISSION');

        $url = "/v1/parc/missions/{$m['id']}/cloturer";
        $this->postJson($url, ['km_retour' => 9990], $this->gestionnaire)->assertStatus(400)->assertJsonPath('erreur.code', 'KM_INCOHERENT');
        $this->postJson($url, ['km_retour' => 10250], $this->gestionnaire)->assertOk()->assertJsonPath('distance', 250);
        $apres = $this->getJson("/v1/parc/vehicules/{$v['id']}", $this->gestionnaire)->json();
        $this->assertSame(['DISPONIBLE', 10250], [$apres['statut'], $apres['kilometrage']]);
        $this->postJson($url, ['km_retour' => 10300], $this->gestionnaire)->assertStatus(400)->assertJsonPath('erreur.code', 'MISSION_CLOSE');

        // Le compteur ne recule jamais, ni par l'application ni directement dans la base
        $this->patchJson("/v1/parc/vehicules/{$v['id']}", ['kilometrage' => 10000], $this->gestionnaire)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'KM_INCOHERENT');
        try {
            DB::transaction(fn () => DB::table('parc.vehicules')->where('id', $v['id'])->update(['kilometrage' => 5000]));
            $this->fail('Le kilométrage ne doit pas pouvoir reculer.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_permis_expire_et_vehicule_immobilise(): void
    {
        $v = $this->vehicule();
        $this->mission($v, $this->chauffeur(permisExpireDans: -1))->assertStatus(400)->assertJsonPath('erreur.code', 'PERMIS_EXPIRE');
        $this->patchJson("/v1/parc/vehicules/{$v['id']}", ['statut' => 'IMMOBILISE', 'commentaire' => 'Accident, attente expertise'],
            $this->gestionnaire)->assertOk()->assertJsonPath('statut', 'IMMOBILISE');
        $this->mission($v, $this->chauffeur())->assertStatus(400)->assertJsonPath('erreur.code', 'VEHICULE_INDISPONIBLE');
    }

    public function test_carburant_consommation_et_pleins_suspects(): void
    {
        $v = $this->vehicule();
        $this->assertNull($this->plein($v, 10300, 40, -30)->assertCreated()->json('consommation'));
        $this->assertEquals(9, $this->plein($v, 10800, 45, -20)->assertCreated()->json('consommation'));
        $this->assertSame([], $this->plein($v, 11300, 40, -10)->assertCreated()->json('anomalies'));

        // Impossible : plus que le réservoir, ou un kilométrage qui recule
        $this->plein($v, 11500, 70, -5)->assertStatus(400)->assertJsonPath('erreur.code', 'LITRES_SUPERIEURS_RESERVOIR');
        $this->plein($v, 11200, 20, -5)->assertStatus(400)->assertJsonPath('erreur.code', 'KM_INCOHERENT');

        // Suspect : 30 L pour 200 km (15 L/100) alors que le véhicule fait 8,5 en moyenne
        $suspect = $this->plein($v, 11500, 30, -5)->assertCreated()->json();
        $this->assertTrue($suspect['suspect']);
        $this->assertStringContainsString('Consommation', $suspect['anomalies'][0]);
        // Suspect : prix au litre très au-dessus du prix habituel
        $cher = $this->plein($v, 12000, 30, -1, prix: 1000)->assertCreated()->json();
        $this->assertStringContainsString('Prix au litre', implode(' ', $cher['anomalies']));

        $url = "/v1/parc/pleins?vehicule_id={$v['id']}&suspects=1";
        $this->assertSame(2, $this->getJson($url, $this->gestionnaire)->json('total'));
        $this->postJson("/v1/parc/pleins/{$suspect['id']}/annuler", ['motif' => 'Ticket saisi deux fois'], $this->gestionnaire)
            ->assertOk()->assertJsonPath('annule', true);
        $this->assertSame(1, $this->getJson($url, $this->gestionnaire)->json('total'));
        $this->assertSame(12000, $this->getJson("/v1/parc/vehicules/{$v['id']}", $this->gestionnaire)->json('kilometrage'));
        $this->assertCount(1, $this->getJson("/v1/parc/alertes?site_id={$this->site->id}", $this->gestionnaire)->json('pleins_suspects'));
    }

    public function test_entretien_avec_pieces_du_magasin(): void
    {
        $v = $this->vehicule();
        $filtre = $this->article('U', ['type_article' => 'PIECE_VEHICULE']);
        $this->entree([['article_id' => $filtre->id, 'quantite' => 5]])->assertCreated();

        $e = $this->postJson('/v1/parc/entretiens', ['vehicule_id' => $v['id'], 'type_entretien' => 'VIDANGE',
            'description' => 'Vidange moteur et filtre à huile', 'garage' => 'Atelier central'], $this->gestionnaire)->assertCreated()->json();
        $this->assertStringStartsWith("ENT-{$this->site->code}-", $e['numero']);
        $this->mission($v, $this->chauffeur())->assertStatus(400)->assertJsonPath('erreur.code', 'VEHICULE_INDISPONIBLE');

        $fini = $this->postJson("/v1/parc/entretiens/{$e['id']}/terminer", ['cout_main_oeuvre' => 25000, 'prochain_km' => 10300,
            'pieces' => [['article_id' => $filtre->id, 'quantite' => 1]]], $this->gestionnaire)->assertOk()->json();
        $this->assertSame('TERMINE', $fini['statut']);
        $this->assertStringStartsWith("BS-{$this->site->code}-", $fini['bon_sortie']);
        $this->assertEquals(4, $this->enStock($filtre));
        $this->assertSame('DISPONIBLE', $this->getJson("/v1/parc/vehicules/{$v['id']}", $this->gestionnaire)->json('statut'));

        // Prochaine vidange à 10 300 km, le véhicule en est à 10 000 : alerte
        $dus = $this->getJson("/v1/parc/alertes?site_id={$this->site->id}", $this->gestionnaire)->json('entretiens_dus');
        $this->assertSame([$v['immatriculation']], array_column($dus, 'immatriculation'));
    }

    public function test_alertes_documents_et_permis(): void
    {
        $bientot = $this->vehicule(expireDans: 10);
        $this->vehicule(documents: false);
        $this->chauffeur(permisExpireDans: 15);

        $a = $this->getJson("/v1/parc/alertes?site_id={$this->site->id}&jours=30", $this->gestionnaire)->assertOk()->json();
        $etats = collect($a['documents'])->groupBy('etat')->map->count()->all();
        $this->assertEquals(['EXPIRE_BIENTOT' => 2, 'MANQUANT' => 2], $etats);
        $this->assertSame($bientot['immatriculation'], collect($a['documents'])->firstWhere('etat', 'EXPIRE_BIENTOT')['immatriculation']);
        $this->assertSame(['EXPIRE_BIENTOT'], array_column($a['permis'], 'etat'));
        $this->assertSame([], $this->getJson("/v1/parc/alertes?site_id={$this->site->id}&jours=5", $this->gestionnaire)->json('permis'));
    }
}
