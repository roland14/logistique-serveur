<?php

namespace Tests\Feature\Prets;

use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Prêts d'outillage aux agents (sortie hors consommation, retour avec état) et retours de matériel sorti en consommation. */
class PretsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $gest;

    private string $agentId;

    private string $directionId;

    private string $serviceId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->gest = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'prets.consulter', 'prets.gerer'], [$this->site]);
        $direction = Direction::create(['code' => $this->code('DT'), 'nom' => 'Direction technique essai'])->refresh();
        $this->agentId = (string) Str::uuid();
        DB::table('socle.demandeurs')->insert(['id' => $this->agentId, 'nom' => 'Paul Okemba', 'matricule' => $this->code('M'),
            'fonction' => 'Technicien fibre', 'direction_id' => $direction->id]);
        $this->directionId = $direction->id;
        $this->serviceId = (string) Str::uuid();
        DB::table('socle.departements')->insert(['id' => $this->serviceId, 'direction_id' => $direction->id,
            'code' => $this->code('SR'), 'nom' => 'Service réseau fibre']);
    }

    private function stock(string $articleId, ?string $type = null): float
    {
        return (float) DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->where('s.site_id', $this->site->id)->where('s.article_id', $articleId)
            ->when($type, fn ($q) => $q->where('e.type_emplacement', $type))->sum('s.quantite');
    }

    public function test_preter_une_soudeuse_et_des_pinces_puis_les_rendre(): void
    {
        $soudeuse = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'OUTILLAGE']);
        $pince = $this->article('U', ['type_article' => 'OUTILLAGE']);
        $cable = $this->article();
        $n = 'SD'.$this->code('');
        $this->entree([['article_id' => $soudeuse->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]],
            ['article_id' => $pince->id, 'quantite' => 5]])->assertCreated();
        DB::table('stock.emplacements')->insert(['id' => (string) Str::uuid(), 'site_id' => $this->site->id, 'code' => 'QUAR',
            'libelle' => 'Quarantaine', 'type_emplacement' => 'QUARANTAINE']);

        // Un consommable ne se prête pas
        $this->entree([['article_id' => $cable->id, 'quantite' => 10]])->assertCreated();
        $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'demandeur_id' => $this->agentId, 'motif' => 'X', 'retour_prevu' => now()->toDateString(),
            'lignes' => [['article_id' => $cable->id, 'quantite' => 1]]], $this->gest)->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_PAS_OUTIL');
        $choix = $this->getJson('/v1/catalogue/articles/choix?types=OUTILLAGE&taille=50', $this->gest)->assertOk()->json('elements');
        $this->assertNotContains($cable->id, array_column($choix, 'id'));

        // Sans le droit des prêts : refusé
        $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'demandeur_id' => $this->agentId, 'motif' => 'X', 'retour_prevu' => now()->toDateString(),
            'lignes' => [['article_id' => $pince->id, 'quantite' => 1]]], $this->mag)->assertForbidden();
        // Un prêt sans date de retour prévue : refusé ; une affectation durable n'en a pas besoin
        $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'demandeur_id' => $this->agentId, 'motif' => 'Raccordement',
            'lignes' => [['article_id' => $pince->id, 'quantite' => 1]]], $this->gest)->assertStatus(400)->assertJsonPath('erreur.code', 'RETOUR_PREVU');

        $pret = $this->postJson('/v1/prets', [
            'site_id' => $this->site->id, 'demandeur_id' => $this->agentId, 'motif' => 'Raccordement fibre Mpila', 'lieu' => 'Central de Mpila',
            'date_pret' => now()->subDays(3)->toDateString(), 'retour_prevu' => now()->subDay()->toDateString(),
            'lignes' => [['article_id' => $soudeuse->id, 'series' => ["{$n}1"], 'compteur' => 15230],
                ['article_id' => $pince->id, 'quantite' => 3]],
        ], $this->gest)->assertCreated()->json();
        $this->assertStringStartsWith('PR-', $pret['numero']);

        // Le matériel n'est plus en stock, mais ce n'est pas de la consommation
        $this->assertEquals(1, $this->stock($soudeuse->id));
        $this->assertEquals(2, $this->stock($pince->id));
        $bs = DB::table('stock.pieces')->where('id', $pret['piece_id'])->first();
        $this->assertSame('PRET', $bs->nature);
        $this->assertSame($pret['numero'], $bs->reference_externe);
        $this->assertSame('SORTI', DB::table('stock.series')->where('numero', "{$n}1")->value('statut'));
        $conso = $this->getJson("/v1/rapports/detail?article_id={$pince->id}&quoi=consommation", $this->gest)->assertOk()->json();
        $this->assertEquals(0, $conso['total']);

        // Le bon de sortie du prêt ne s'annule pas depuis le stock
        $this->postJson("/v1/stock/bons/{$pret['piece_id']}/annuler", ['motif' => 'Essai'], $this->gest)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');

        // En retard : visible dans la liste et sur la fiche de l'agent
        $retards = $this->getJson("/v1/prets?statut=EN_RETARD&site_id={$this->site->id}", $this->gest)->assertOk()->json('elements');
        $this->assertSame([$pret['id']], array_column($retards, 'id'));
        $this->assertSame(1, $retards[0]['jours_retard']);
        $agent = $this->getJson("/v1/prets/agents/{$this->agentId}", $this->gest)->assertOk()->json();
        $this->assertCount(2, $agent['en_main']);
        $this->assertTrue($agent['en_main'][0]['en_retard']);

        $detail = $this->getJson("/v1/prets/{$pret['id']}", $this->gest)->assertOk()->json();
        $this->assertCount(2, $detail['lignes']);
        [$lSoudeuse, $lPince] = $detail['lignes'];
        $this->assertSame("{$n}1", $lSoudeuse['serie']);
        $this->assertEquals(15230, $lSoudeuse['compteur_depart']);

        // Fiche de prêt imprimable
        $pdf = $this->get("/v1/prets/{$pret['id']}/fiche", $this->gest)->assertOk();
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        // Premier retour : 2 pinces en bon état, 1 de trop refusée
        $this->postJson("/v1/prets/{$pret['id']}/retours", ['lignes' => [['ligne_id' => $lPince['id'], 'quantite' => 4, 'etat' => 'BON']]], $this->gest)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEPASSE_RESTE');
        $r1 = $this->postJson("/v1/prets/{$pret['id']}/retours", ['lignes' => [['ligne_id' => $lPince['id'], 'quantite' => 2, 'etat' => 'BON']]],
            $this->gest)->assertOk()->json();
        $this->assertSame('EN_COURS', $r1['statut']);
        $this->assertEquals(4, $this->stock($pince->id));
        $this->assertSame('RETOUR_PRET', DB::table('stock.pieces')->where('id', $r1['piece_id'])->value('nature'));
        // Un prêt avec un retour ne s'annule plus
        $this->postJson("/v1/prets/{$pret['id']}/annuler", ['motif' => 'Erreur'], $this->gest)->assertStatus(400);

        // Second retour : la soudeuse à réviser (en quarantaine, avec son compteur), la dernière pince perdue
        $r2 = $this->postJson("/v1/prets/{$pret['id']}/retours", ['lignes' => [
            ['ligne_id' => $lSoudeuse['id'], 'etat' => 'A_REVISER', 'compteur' => 15890, 'remarque' => 'Électrodes usées'],
            ['ligne_id' => $lPince['id'], 'quantite' => 1, 'etat' => 'PERDU'],
        ], 'nouvelle_personne' => ['nom' => 'Marcel Ibara', 'direction_id' => $this->directionId, 'departement_id' => $this->serviceId]], $this->gest)->assertOk()->json();
        $this->assertSame('RENDU', $r2['statut']);
        $this->assertEquals(2, $this->stock($soudeuse->id));
        $this->assertEquals(1, $this->stock($soudeuse->id, 'QUARANTAINE'));
        $this->assertEquals(4, $this->stock($pince->id));
        $this->assertSame('EN_STOCK', DB::table('stock.series')->where('numero', "{$n}1")->value('statut'));

        $detail = $this->getJson("/v1/prets/{$pret['id']}", $this->gest)->assertOk()->json();
        $this->assertSame('RENDU', $detail['statut']);
        $this->assertCount(2, $detail['retours']);
        // Premier retour : rapporté par l'emprunteur ; second : par un collègue envoyé à sa place
        $this->assertTrue($detail['retours'][0]['par_emprunteur']);
        $this->assertSame('Marcel Ibara', $detail['retours'][1]['rendu_par']);
        $this->assertFalse($detail['retours'][1]['par_emprunteur']);
        $this->assertSame('Service réseau fibre', $detail['retours'][1]['rendu_par_service']);
        // La personne a été ajoutée à la base des demandeurs, avec sa direction et son service
        $this->assertDatabaseHas('socle.demandeurs', ['nom' => 'Marcel Ibara', 'direction_id' => $this->directionId, 'departement_id' => $this->serviceId]);
        $this->assertStringContainsString('rapporté par Marcel Ibara', (string) DB::table('stock.pieces')->where('id', $r2['piece_id'])->value('commentaire'));
        $this->assertEquals(15890, $detail['lignes'][0]['compteur_retour']);
        $this->assertSame('À réviser', $detail['lignes'][0]['libelle_etat']);
        $this->assertEquals(1, $detail['lignes'][1]['quantite_perdue']);
        $this->postJson("/v1/prets/{$pret['id']}/retours", ['lignes' => [['ligne_id' => $lPince['id'], 'quantite' => 1, 'etat' => 'BON']]], $this->gest)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'PRET_CLOS');
        $agent = $this->getJson("/v1/prets/agents/{$this->agentId}", $this->gest)->assertOk()->json();
        $this->assertSame([], $agent['en_main']);
        $this->assertSame(1, $agent['bilan']['abimes']);
        $this->assertSame(1, $agent['bilan']['perdus']);
    }

    public function test_affectation_puis_annulation_et_outil_perdu(): void
    {
        $tel = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $n = 'TL'.$this->code('');
        $this->entree([['article_id' => $tel->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]])->assertCreated();

        // Affectation saisie par erreur : annulée, le téléphone revient en stock
        $a = $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'type_pret' => 'AFFECTATION', 'demandeur_id' => $this->agentId,
            'motif' => 'Téléphone de service', 'lignes' => [['article_id' => $tel->id, 'series' => ["{$n}1"]]]], $this->gest)->assertCreated()->json();
        $this->assertEquals(1, $this->stock($tel->id));
        $this->postJson("/v1/prets/{$a['id']}/annuler", ['motif' => 'Mauvais agent'], $this->gest)->assertOk()->assertJsonPath('statut', 'ANNULE');
        $this->assertEquals(2, $this->stock($tel->id));

        // Affectation, puis téléphone perdu : il ne rentre pas et son numéro passe « perdu »
        $b = $this->postJson('/v1/prets', ['site_id' => $this->site->id, 'type_pret' => 'AFFECTATION', 'demandeur_id' => $this->agentId,
            'motif' => 'Téléphone de service', 'lignes' => [['article_id' => $tel->id, 'series' => ["{$n}2"]]]], $this->gest)->assertCreated()->json();
        $this->assertNull($this->getJson("/v1/prets/{$b['id']}", $this->gest)->json('retour_prevu'));
        $ligne = $this->getJson("/v1/prets/{$b['id']}", $this->gest)->json('lignes.0.id');
        $r = $this->postJson("/v1/prets/{$b['id']}/retours", ['lignes' => [['ligne_id' => $ligne, 'etat' => 'PERDU', 'remarque' => 'Volé']]], $this->gest)
            ->assertOk()->json();
        $this->assertNull($r['piece_id']);
        $this->assertSame('PERDU', DB::table('stock.series')->where('numero', "{$n}2")->value('statut'));
        $this->assertEquals(1, $this->stock($tel->id));
    }

    public function test_retour_de_materiel_sorti_en_consommation(): void
    {
        $cable = $this->article();
        $this->entree([['article_id' => $cable->id, 'quantite' => 100]])->assertCreated();
        $bs = $this->sortie([['article_id' => $cable->id, 'quantite' => 30]])->assertCreated()->json();

        $r = $this->getJson("/v1/stock/bons/{$bs['id']}/retour", $this->mag)->assertOk()->json();
        $this->assertTrue($r['retournable']);
        $this->assertEquals(30, $r['lignes'][0]['reste']);

        $this->postJson("/v1/stock/bons/{$bs['id']}/retour", ['lignes' => [['article_id' => $cable->id, 'quantite' => 31]]], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEPASSE_RESTE');
        $be = $this->postJson("/v1/stock/bons/{$bs['id']}/retour", ['commentaire' => 'Reste du chantier',
            'lignes' => [['article_id' => $cable->id, 'quantite' => 12]]], $this->mag)->assertCreated()->json();
        $this->assertSame('RETOUR_SORTIE', $be['nature']);
        $this->assertEquals(82, $this->stock($cable->id));
        $this->assertEquals(18, $this->getJson("/v1/stock/bons/{$bs['id']}/retour", $this->mag)->json('lignes.0.reste'));

        // Consommation nette : 30 sortis - 12 rendus
        $conso = $this->getJson("/v1/rapports/detail?article_id={$cable->id}&quoi=consommation", $this->gest)->assertOk()->json();
        $this->assertEquals(18, $conso['total']);

        // La sortie ne s'annule plus tant que le retour est valide ; une fois le retour annulé, si
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Essai'], $this->mag)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ANNULATION_IMPOSSIBLE');
        $this->postJson("/v1/stock/bons/{$be['id']}/annuler", ['motif' => 'Erreur de quantité'], $this->mag)->assertOk();
        $this->postJson("/v1/stock/bons/{$bs['id']}/annuler", ['motif' => 'Essai'], $this->mag)->assertOk();
        $this->assertEquals(100, $this->stock($cable->id));
    }

    public function test_une_nouvelle_personne_sans_service_est_refusee(): void
    {
        // Contrôlé avant tout traitement : nom, direction et service obligatoires
        $this->postJson('/v1/prets/'.Str::uuid().'/retour', ['lignes' => [['ligne_id' => (string) Str::uuid(), 'quantite' => 1]],
            'nouvelle_personne' => ['nom' => 'Marcel Ibara', 'direction_id' => $this->directionId]], $this->gest)
            ->assertStatus(422);
        $this->assertDatabaseMissing('socle.demandeurs', ['nom' => 'Marcel Ibara']);
    }
}
