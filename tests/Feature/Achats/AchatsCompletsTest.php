<?php

namespace Tests\Feature\Achats;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Achats complets : demandes d'achat, consultations et devis, retours fournisseur, notation des fournisseurs. */
class AchatsCompletsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $demandeur;

    private array $approbateur;

    /** Acheteur : consulte, commande, renvoie, évalue (et a les droits du stock pour les retours). */
    private array $acheteur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->demandeur = $this->connecterAvec(['achats.da.saisir', 'achats.prix.voir'], [$this->site]);
        $this->approbateur = $this->connecterAvec(['achats.consulter', 'achats.da.approuver', 'achats.commandes.valider', 'achats.prix.voir'], [$this->site]);
        $this->acheteur = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'achats.consulter', 'achats.commandes.saisir',
            'achats.consultations.gerer', 'achats.retours.saisir', 'achats.fournisseurs.gerer', 'achats.fournisseurs.evaluer', 'achats.prix.voir'], [$this->site]);
    }

    private function fournisseur(string $nom): array
    {
        return $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('esf'), 'nom' => $nom, 'delai_jours' => 15], $this->acheteur)
            ->assertCreated()->json();
    }

    private function demandeAchat(array $lignes, array $champs = []): TestResponse
    {
        return $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Extension réseau FTTH Mfilou',
            'justification' => 'Chantier de 200 abonnés', 'lignes' => $lignes, ...$champs], $this->demandeur);
    }

    public function test_demande_d_achat_approuvee_puis_commandee(): void
    {
        $a = $this->article();
        $b = $this->article();
        $da = $this->demandeAchat([['article_id' => $a->id, 'quantite' => 50, 'prix_estime' => 45000],
            ['article_id' => $b->id, 'quantite' => 3]], ['priorite' => 'URGENTE'])->assertCreated()->json();
        $this->assertStringStartsWith("DA-{$this->site->code}-", $da['numero']);
        $this->assertEquals(['SOUMISE', 2, 2250000], [$da['statut'], $da['nb_lignes'], $da['montant_estime']]);
        // L'auteur voit sa demande même sans « achats.consulter »
        $this->getJson("/v1/achats/demandes-achat/{$da['id']}", $this->demandeur)->assertOk();
        $this->assertSame([$da['id']], array_column($this->getJson('/v1/achats/demandes-achat', $this->demandeur)->json('elements'), 'id'));

        // Pas de commande avant l'approbation ; on n'approuve pas sa propre demande
        $four = $this->fournisseur('Huawei Technologies Congo');
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/commander", ['fournisseur_id' => $four['id']], $this->acheteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');
        $moiMeme = $this->connecterAvec(['achats.da.saisir', 'achats.da.approuver', 'achats.consulter', 'achats.prix.voir'], [$this->site]);
        $mienne = $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Outillage',
            'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $moiMeme)->assertCreated()->json();
        $this->postJson("/v1/achats/demandes-achat/{$mienne['id']}/approuver", [], $moiMeme)->assertForbidden()
            ->assertJsonPath('erreur.code', 'APPROBATION_PAR_LE_DEMANDEUR');
        $this->postJson("/v1/achats/demandes-achat/{$mienne['id']}/rejeter", ['motif' => 'Budget épuisé'], $this->approbateur)
            ->assertOk()->assertJsonPath('statut', 'REJETEE');

        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/approuver", ['commentaire' => 'Accord'], $this->approbateur)
            ->assertOk()->assertJsonPath('statut', 'APPROUVEE');
        $ligneB = collect($this->getJson("/v1/achats/demandes-achat/{$da['id']}", $this->acheteur)->json('lignes'))->firstWhere('article_id', $b->id);
        $bc = $this->postJson("/v1/achats/demandes-achat/{$da['id']}/commander", ['fournisseur_id' => $four['id'],
            'prix' => [['da_ligne_id' => $ligneB['id'], 'prix_unitaire' => 1200]]], $this->acheteur)->assertCreated()->json();
        $this->assertSame(['SAISIE', 2], [$bc['statut'], $bc['nb_lignes']]);
        $this->assertEquals(50 * 45000 + 3 * 1200, $bc['montant']);           // prix estimé, sauf le prix donné
        $apres = $this->getJson("/v1/achats/demandes-achat/{$da['id']}", $this->acheteur)->json();
        $this->assertSame(['COMMANDEE', $bc['numero']], [$apres['statut'], $apres['commande']]);
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/annuler", ['motif' => 'Trop tard'], $this->approbateur)->assertStatus(400);
    }

    public function test_consultation_comparaison_et_attribution(): void
    {
        $a = $this->article();
        $b = $this->article();
        $da = $this->demandeAchat([['article_id' => $a->id, 'quantite' => 10], ['article_id' => $b->id, 'quantite' => 100]])->json();
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/approuver", [], $this->approbateur)->assertOk();

        $cf = $this->postJson('/v1/achats/consultations', ['demande_achat_id' => $da['id'], 'date_limite' => now()->addDays(5)->toDateString()],
            $this->acheteur)->assertCreated()->json();
        $this->assertStringStartsWith("CF-{$this->site->code}-", $cf['numero']);
        $this->assertCount(2, $cf['lignes']);
        $this->postJson('/v1/achats/consultations', ['demande_achat_id' => $da['id']], $this->acheteur)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'CONSULTATION_DEJA_OUVERTE');
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/commander", ['fournisseur_id' => $this->fournisseur('Fournisseur sans devis')['id']], $this->acheteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CONSULTATION_EN_COURS');

        [$la, $lb] = [collect($cf['lignes'])->firstWhere('article_id', $a->id)['id'], collect($cf['lignes'])->firstWhere('article_id', $b->id)['id']];
        $huawei = $this->fournisseur('Huawei Congo');
        $ericsson = $this->fournisseur('Ericsson Congo');
        $partiel = $this->fournisseur('Câbles Plus');
        $devis = fn (array $f, array $prix, int $delai) => $this->postJson("/v1/achats/consultations/{$cf['id']}/devis", ['fournisseur_id' => $f['id'],
            'reference' => 'PF-'.$f['code'], 'delai_jours' => $delai, 'lignes' => $prix], $this->acheteur);
        $devis($huawei, [['consultation_ligne_id' => $la, 'prix_unitaire' => 40000], ['consultation_ligne_id' => $lb, 'prix_unitaire' => 250]], 30)->assertCreated();
        $devis($ericsson, [['consultation_ligne_id' => $la, 'prix_unitaire' => 41000], ['consultation_ligne_id' => $lb, 'prix_unitaire' => 240]], 7)->assertCreated();
        $devis($partiel, [['consultation_ligne_id' => $lb, 'prix_unitaire' => 100]], 5)->assertCreated();
        // Un fournisseur qui revoit son prix remplace son devis
        $devis($huawei, [['consultation_ligne_id' => $la, 'prix_unitaire' => 39000], ['consultation_ligne_id' => $lb, 'prix_unitaire' => 250]], 30)->assertCreated();

        $cmp = $this->getJson("/v1/achats/consultations/{$cf['id']}/comparaison", $this->acheteur)->assertOk()->json();
        $offres = collect($cmp['offres'])->keyBy('fournisseur_id');
        $this->assertCount(3, $offres);
        $this->assertEquals(10 * 39000 + 100 * 250, $offres[$huawei['id']]['total']);
        $this->assertFalse($offres[$partiel['id']]['complet']);
        $this->assertSame($offres[$huawei['id']]['devis_id'], $cmp['devis_conseille_id']);   // moins cher parmi les offres complètes
        $ligneB = collect($cmp['lignes'])->firstWhere('id', $lb);
        $this->assertTrue(collect($ligneB['prix'])->firstWhere('devis_id', $offres[$partiel['id']]['devis_id'])['meilleur']);

        // Retenir Ericsson (plus rapide) demande un motif
        $choix = $offres[$ericsson['id']]['devis_id'];
        $this->postJson("/v1/achats/consultations/{$cf['id']}/attribuer", ['devis_id' => $choix], $this->acheteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'MOTIF_CHOIX_OBLIGATOIRE');
        $bc = $this->postJson("/v1/achats/consultations/{$cf['id']}/attribuer", ['devis_id' => $choix,
            'motif_choix' => 'Livraison en 7 jours contre 30 : chantier urgent'], $this->acheteur)->assertCreated()->json();
        $this->assertSame([$ericsson['id'], 'SAISIE', 'PF-'.$ericsson['code']], [$bc['fournisseur_id'], $bc['statut'], $bc['reference_fournisseur']]);
        $this->assertEquals(10 * 41000 + 100 * 240, $bc['montant']);

        $apres = $this->getJson("/v1/achats/consultations/{$cf['id']}", $this->acheteur)->json();
        $this->assertSame(['ATTRIBUEE', $choix, $bc['numero']], [$apres['statut'], $apres['devis_retenu_id'], $apres['commande']]);
        $this->assertSame('COMMANDEE', $this->getJson("/v1/achats/demandes-achat/{$da['id']}", $this->acheteur)->json('statut'));
        // Consultation close : les devis sont figés
        $devis($huawei, [['consultation_ligne_id' => $la, 'prix_unitaire' => 1]], 1)->assertStatus(400)
            ->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');
    }

    public function test_retour_fournisseur_avoir_et_remplacement(): void
    {
        $four = $this->fournisseur('Huawei Technologies Congo');
        $a = $this->article();
        $autre = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 1000], ['article_id' => $autre->id, 'quantite' => 1]],
            [], $this->acheteur)->assertCreated();
        $retour = fn (float $q) => $this->postJson('/v1/achats/retours', ['site_id' => $this->site->id, 'fournisseur_id' => $four['id'],
            'motif' => 'ENDOMMAGE', 'description' => 'Boîtiers fissurés', 'lignes' => [['article_id' => $a->id, 'quantite' => $q]]], $this->acheteur);

        $r1 = $retour(2)->assertCreated()->json();
        $this->assertStringStartsWith("RF-{$this->site->code}-", $r1['numero']);
        $this->assertSame(['EN_ATTENTE', false], [$r1['statut'], $r1['bon_sortie_annule']]);
        $this->assertEquals(8, $this->enStock($a));
        $this->assertSame('RETOUR_FOURNISSEUR', DB::table('stock.pieces')->where('id', $r1['piece_sortie_id'])->value('nature'));

        $this->postJson("/v1/achats/retours/{$r1['id']}/regler", ['reglement' => 'AVOIR'], $this->acheteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'REFERENCE_OBLIGATOIRE');
        $regle = $this->postJson("/v1/achats/retours/{$r1['id']}/regler", ['reglement' => 'AVOIR', 'reference' => 'AV-2026-15', 'montant' => 2000],
            $this->acheteur)->assertOk()->json();
        // JSON : 2000.0 revient en 2000, d'où assertEquals
        $this->assertEquals(['REGLE', 'AVOIR', 2000], [$regle['statut'], $regle['reglement'], $regle['montant_avoir']]);
        $this->postJson("/v1/achats/retours/{$r1['id']}/regler", ['reglement' => 'SANS_SUITE'], $this->acheteur)->assertStatus(400);

        // Remplacement : le matériel revient au coût de départ
        $r2 = $retour(1)->assertCreated()->json();
        $valeurAvant = (float) DB::table('stock.couts')->where('site_id', $this->site->id)->where('article_id', $a->id)->value('valeur');
        $this->postJson("/v1/achats/retours/{$r2['id']}/recevoir", ['reglement' => 'REMPLACEMENT', 'numero_bl' => 'BL-R-1',
            'lignes' => [['article_id' => $autre->id, 'quantite' => 1]]], $this->acheteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_NON_RETOURNE');
        $recu = $this->postJson("/v1/achats/retours/{$r2['id']}/recevoir", ['reglement' => 'REMPLACEMENT', 'numero_bl' => 'BL-R-1',
            'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $this->acheteur)->assertCreated()->json();
        $this->assertSame(['REGLE', 'REMPLACEMENT'], [$recu['statut'], $recu['reglement']]);
        $this->assertNotNull($recu['bon_entree']);
        $this->assertEquals(8, $this->enStock($a));
        $this->assertEqualsWithDelta($valeurAvant + 1000,
            (float) DB::table('stock.couts')->where('site_id', $this->site->id)->where('article_id', $a->id)->value('valeur'), 0.01);

        // Un retour réglé ne se modifie plus, même en base
        $this->expectException(QueryException::class);
        DB::table('achats.retours')->where('id', $r1['id'])->update(['description' => 'Autre']);
    }

    public function test_notation_des_fournisseurs(): void
    {
        $four = $this->fournisseur('Ericsson Congo');
        $a = $this->article();
        $bc = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $four['id'], 'objet' => 'ONT',
            'lignes' => [['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 1000]]], $this->acheteur)->assertCreated()->json();
        $this->postJson("/v1/achats/commandes/{$bc['id']}/valider", [], $this->approbateur)->assertOk();
        $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-1',
            'lignes' => [['ligne_id' => $bc['lignes'][0]['id'], 'quantite' => 10]]], $this->acheteur)->assertCreated();
        $this->postJson('/v1/achats/retours', ['site_id' => $this->site->id, 'fournisseur_id' => $four['id'], 'commande_id' => $bc['id'],
            'motif' => 'NON_CONFORME', 'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $this->acheteur)->assertCreated();

        $evaluation = ['commande_id' => $bc['id'], 'qualite' => 4, 'delai' => 5, 'prix' => 4, 'service' => 5, 'commentaire' => 'Sérieux'];
        $this->postJson("/v1/achats/fournisseurs/{$four['id']}/evaluations", $evaluation, $this->acheteur)->assertCreated();
        $this->postJson("/v1/achats/fournisseurs/{$four['id']}/evaluations", $evaluation, $this->acheteur)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'DEJA_EVALUE');
        $this->postJson("/v1/achats/fournisseurs/{$four['id']}/evaluations", [...$evaluation, 'qualite' => 6], $this->acheteur)->assertStatus(422);

        $p = $this->getJson("/v1/achats/fournisseurs/{$four['id']}/performance", $this->acheteur)->assertOk()->json();
        // Livré en entier à temps (100 %), 1 sur 10 renvoyé (90 %), appréciation 4,5
        $this->assertEquals([1, 100, 90, 4.5, 1], [$p['nb_commandes'], $p['ponctualite'], $p['conformite'], $p['appreciation'], $p['nb_retours']]);
        $this->assertEquals([4.7, 'A'], [$p['note'], $p['classe']]);       // 5 × 35 % + 4,5 × 35 % + 4,5 × 30 %
        $this->assertContains($four['id'], array_column($this->getJson('/v1/achats/fournisseurs-classement', $this->acheteur)->assertOk()->json(),
            'fournisseur_id'));
    }
}
