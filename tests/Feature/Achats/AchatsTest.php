<?php

namespace Tests\Feature\Achats;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Achats : fournisseurs, bons de commande (saisie, validation), réceptions en plusieurs fois, reliquats. */
class AchatsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    /** Chef magasin : rédige les bons de commande. */
    private array $redacteur;

    /** Responsable logistique : valide, clôture, gère les fournisseurs. */
    private array $valideur;

    /** Magasinier : réceptionne. */
    private array $receptionnaire;

    private array $fournisseur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->redacteur = $this->connecterAvec(['achats.consulter', 'achats.commandes.saisir', 'stock.consulter', 'achats.prix.voir'], [$this->site]);
        $this->valideur = $this->connecterAvec(['achats.consulter', 'achats.commandes.saisir', 'achats.commandes.valider',
            'achats.commandes.gerer', 'achats.fournisseurs.gerer', 'stock.consulter', 'stock.annuler', 'achats.prix.voir'], [$this->site]);
        $this->receptionnaire = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'achats.consulter', 'achats.prix.voir'], [$this->site]);
        $this->fournisseur = $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('esf'), 'nom' => 'Huawei Technologies Congo',
            'delai_jours' => 30], $this->valideur)->assertCreated()->json();
    }

    private function commander(array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $this->fournisseur['id'],
            'objet' => 'Réapprovisionnement câbles et ONT', 'lignes' => $lignes, ...$champs], $entetes ?? $this->redacteur);
    }

    private function action(string $id, string $action, array $corps = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson("/v1/achats/commandes/{$id}/{$action}", $corps, $entetes ?? $this->valideur);
    }

    private function recevoir(string $id, array $lignes, string $bl = 'BL-0001'): TestResponse
    {
        return $this->action($id, 'reception', ['numero_bl' => $bl, 'lignes' => $lignes], $this->receptionnaire);
    }

    private function ligne(array $commande, string $articleId): string
    {
        return collect($commande['lignes'])->firstWhere('article_id', $articleId)['id'];
    }

    public function test_fournisseurs(): void
    {
        $this->assertSame(strtoupper($this->fournisseur['code']), $this->fournisseur['code']);
        $this->assertTrue($this->fournisseur['actif']);
        $this->postJson('/v1/achats/fournisseurs', ['code' => $this->fournisseur['code'], 'nom' => 'Doublon'], $this->valideur)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'CODE_DEJA_UTILISE');
        $this->patchJson("/v1/achats/fournisseurs/{$this->fournisseur['id']}", ['code' => 'AUTRE'], $this->valideur)->assertStatus(422);
        $this->patchJson("/v1/achats/fournisseurs/{$this->fournisseur['id']}", ['telephone' => '+242 06 000 00 00'], $this->valideur)
            ->assertOk()->assertJsonPath('telephone', '+242 06 000 00 00');

        // Consultation ouverte, gestion réservée
        $this->assertSame(1, $this->getJson('/v1/achats/fournisseurs?recherche='.$this->fournisseur['code'], $this->redacteur)->json('total'));
        $this->postJson('/v1/achats/fournisseurs', ['code' => 'X1', 'nom' => 'Essai'], $this->redacteur)->assertForbidden();
    }

    public function test_cycle_saisie_validation_receptions_en_deux_fois(): void
    {
        $a = $this->article();
        $b = $this->article();
        $bc = $this->commander([['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 1500],
            ['article_id' => $b->id, 'quantite' => 5, 'prix_unitaire' => 200]])->assertCreated()->json();
        $this->assertSame("BC-{$this->site->code}".$this->suffixe(1), $bc['numero']);
        $this->assertEquals(16000, $bc['montant']);
        $this->assertSame(Dates::aujourdhui()->addDays(30)->toDateString(), $bc['date_livraison_prevue']);   // délai du fournisseur

        // Corrigé avant validation
        $bc = $this->patchJson("/v1/achats/commandes/{$bc['id']}", ['lignes' => [['article_id' => $a->id, 'quantite' => 8, 'prix_unitaire' => 1500],
            ['article_id' => $b->id, 'quantite' => 5, 'prix_unitaire' => 200]]], $this->redacteur)->assertOk()->json();
        $this->assertEquals(13000, $bc['montant']);
        $this->recevoir($bc['id'], [['ligne_id' => $this->ligne($bc, $a->id), 'quantite' => 1]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');

        $bc = $this->action($bc['id'], 'valider')->assertOk()->json();
        $this->assertSame('VALIDEE', $bc['statut']);
        $this->patchJson("/v1/achats/commandes/{$bc['id']}", ['objet' => 'Autre'], $this->redacteur)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');

        // Première livraison : 5 sur 8 de A
        $r = $this->recevoir($bc['id'], [['ligne_id' => $this->ligne($bc, $a->id), 'quantite' => 5]], 'BL-HW-778')->assertCreated()->json();
        $this->assertStringStartsWith("BE-{$this->site->code}-", $r['bon_entree']);
        $this->assertSame('PARTIELLE', $r['avancement']);
        $bon = $this->getJson("/v1/stock/bons/{$r['bon_entree_id']}", $this->receptionnaire)->json();
        $this->assertSame([$bc['numero'], 'BL-HW-778', 'Huawei Technologies Congo'], [$bon['reference_externe'], $bon['numero_bl'], $bon['fournisseur']]);
        $this->assertEquals(5, $this->enStock($a));

        $this->recevoir($bc['id'], [['ligne_id' => $this->ligne($bc, $a->id), 'quantite' => 4]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEPASSE_RESTE')->assertJsonPath('erreur.details.reste', 3);

        // Deuxième livraison : le reste
        $r = $this->recevoir($bc['id'], [['ligne_id' => $this->ligne($bc, $a->id), 'quantite' => 3], ['ligne_id' => $this->ligne($bc, $b->id), 'quantite' => 5]],
            'BL-HW-801')->assertCreated()->json();
        $this->assertSame('RECUE', $r['avancement']);
        $this->assertCount(2, $r['bons_d_entree']);
        $this->assertSame(0, $this->getJson("/v1/achats/commandes?a_recevoir=1&site_id={$this->site->id}", $this->valideur)->json('total'));
        $this->assertSame(['CREATION', 'MODIFICATION', 'VALIDATION', 'RECEPTION', 'RECEPTION'], array_column($r['historique'], 'action'));
    }

    public function test_reliquat_annulation_du_bon_d_entree_et_cloture(): void
    {
        $a = $this->article();
        $bc = $this->commander([['article_id' => $a->id, 'quantite' => 10]])->json();
        $this->action($bc['id'], 'valider')->assertOk();
        $r = $this->recevoir($bc['id'], [['ligne_id' => $bc['lignes'][0]['id'], 'quantite' => 6]])->json();

        // Bon d'entrée annulé (erreur de saisie) : la quantité redevient à recevoir
        $this->postJson("/v1/stock/bons/{$r['bon_entree_id']}/annuler", ['motif' => 'Mauvais bon de livraison'], $this->receptionnaire)->assertOk();
        $apres = $this->getJson("/v1/achats/commandes/{$bc['id']}", $this->valideur)->json();
        $this->assertSame('NON_RECUE', $apres['avancement']);
        $this->assertEquals(10, $apres['lignes'][0]['reste_a_recevoir']);

        $this->recevoir($bc['id'], [['ligne_id' => $bc['lignes'][0]['id'], 'quantite' => 7]])->assertCreated();
        $this->action($bc['id'], 'annuler', ['motif' => 'Commande abandonnée'])->assertStatus(400)->assertJsonPath('erreur.code', 'DEJA_RECUE');
        $clos = $this->action($bc['id'], 'cloturer', ['motif' => 'Rupture chez le fournisseur'])->assertOk()->json();
        $this->assertSame(['CLOTUREE', 'PARTIELLE'], [$clos['statut'], $clos['avancement']]);
        $this->recevoir($bc['id'], [['ligne_id' => $bc['lignes'][0]['id'], 'quantite' => 1]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'STATUT_INCOMPATIBLE');
    }

    public function test_reception_avec_lots_et_numeros_de_serie(): void
    {
        $lot = $this->article('U', ['mode_suivi' => 'LOT', 'perissable' => true]);
        $ont = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $bc = $this->commander([['article_id' => $lot->id, 'quantite' => 4], ['article_id' => $ont->id, 'quantite' => 2]])->json();
        $this->action($bc['id'], 'valider')->assertOk();
        $n = $this->code('SN');

        $this->recevoir($bc['id'], [['ligne_id' => $this->ligne($bc, $ont->id), 'quantite' => 2, 'series' => ["{$n}1"]]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'SERIES_NOMBRE');
        $this->recevoir($bc['id'], [
            ['ligne_id' => $this->ligne($bc, $lot->id), 'quantite' => 4, 'lot' => 'L2026-12',
                'date_peremption' => Dates::aujourdhui()->addYear()->toDateString()],
            ['ligne_id' => $this->ligne($bc, $ont->id), 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]],
        ])->assertCreated()->assertJsonPath('avancement', 'RECUE');
        $this->assertSame('EN_STOCK', $this->getJson("/v1/stock/series?recherche={$n}2", $this->receptionnaire)->json('elements.0.statut'));
        $this->assertSame('L2026-12', $this->getJson("/v1/stock/lots?article_id={$lot->id}", $this->receptionnaire)->json('0.numero'));
    }

    public function test_retards_controles_et_perimetre(): void
    {
        $a = $this->article();
        $this->commander([['article_id' => $a->id, 'quantite' => 1]], ['date_livraison_prevue' => Dates::aujourdhui()->subDay()->toDateString()])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_LIVRAISON_PASSEE');
        $this->commander([['article_id' => $a->id, 'quantite' => 1], ['article_id' => $a->id, 'quantite' => 2]])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_EN_DOUBLE');

        // Le valideur ne valide pas un bon qu'il a lui-même saisi
        $propre = $this->commander([['article_id' => $a->id, 'quantite' => 1]], [], $this->valideur)->json();
        $this->action($propre['id'], 'valider')->assertForbidden()->assertJsonPath('erreur.code', 'VALIDATION_PAR_LE_REDACTEUR');

        // Livraison attendue hier, rien reçu : en retard
        $bc = $this->commander([['article_id' => $a->id, 'quantite' => 3]])->json();
        $this->action($bc['id'], 'valider')->assertOk();
        DB::table('achats.commandes')->where('id', $bc['id'])->update(['date_livraison_prevue' => Dates::aujourdhui()->subDay()->toDateString()]);
        $retards = $this->getJson("/v1/achats/commandes?en_retard=1&site_id={$this->site->id}", $this->valideur)->json('elements');
        $this->assertSame([$bc['numero']], array_column($retards, 'numero'));
        $this->assertTrue($retards[0]['en_retard']);

        // Fournisseur désactivé : plus de nouveau bon
        $this->patchJson("/v1/achats/fournisseurs/{$this->fournisseur['id']}", ['actif' => false], $this->valideur)->assertOk();
        $this->commander([['article_id' => $a->id, 'quantite' => 1]])->assertStatus(400)->assertJsonPath('erreur.code', 'FOURNISSEUR_INACTIF');

        // Hors périmètre : invisible ; lignes d'un bon validé : intouchables
        $ailleurs = $this->connecterAvec(['achats.consulter', 'achats.commandes.valider', 'achats.prix.voir'], [$this->creerSite()]);
        $this->getJson("/v1/achats/commandes/{$bc['id']}", $ailleurs)->assertNotFound();
        try {
            DB::transaction(fn () => DB::table('achats.lignes')->where('commande_id', $bc['id'])->update(['quantite' => 99]));
            $this->fail('Les lignes d\'un bon validé ne doivent pas pouvoir changer.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }
}
