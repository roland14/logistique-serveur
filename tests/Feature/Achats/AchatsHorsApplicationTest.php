<?php

namespace Tests\Feature\Achats;

use App\Modules\Notifications\Services\Alertes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/**
 * Service achats hors de l'application : le magasin demande (d'après les seuils), la responsable logistique approuve
 * puis enregistre le bon de commande des achats (déjà validé) ; le magasin voit ce qui arrive, sans les prix.
 */
class AchatsHorsApplicationTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private function types(array $entetes): array
    {
        return array_column($this->getJson('/v1/notifications', $entetes)->assertOk()->json('elements'), 'type');
    }

    public function test_de_la_demande_du_magasin_au_bon_des_achats(): void
    {
        $this->preparerStock();
        $magasinier = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'achats.consulter', 'achats.da.saisir'], [$this->site]);
        $responsable = $this->connecterAvec(['achats.consulter', 'achats.da.approuver', 'achats.commandes.saisir', 'achats.commandes.valider',
            'stock.consulter'], [$this->site]);
        $f = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FA'), 'nom' => 'Fournisseur achats essai'], 'id');
        $a = $this->article();
        DB::table('stock.seuils')->insert(['site_id' => $this->site->id, 'article_id' => $a->id, 'minimum' => 10, 'maximum' => 50]);

        // Proposition d'après les seuils : 50 pour revenir au maximum
        $p = $this->getJson("/v1/achats/proposition-demande?site_id={$this->site->id}", $magasinier)->assertOk()->json();
        $this->assertEquals(50, collect($p)->firstWhere('article_id', $a->id)['quantite']);

        // Le magasinier demande 30 : la proposition retombe à 20 (ce qui est déjà demandé n'est pas redemandé)
        $da = $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Réappro seuils',
            'lignes' => [['article_id' => $a->id, 'quantite' => 30]]], $magasinier)->assertCreated()->json();
        $p = $this->getJson("/v1/achats/proposition-demande?site_id={$this->site->id}", $magasinier)->assertOk()->json();
        $ligne = collect($p)->firstWhere('article_id', $a->id);
        $this->assertEquals(20, $ligne['quantite']);
        $this->assertEquals(30, $ligne['deja_demande']);
        $enCours = $this->getJson("/v1/achats/en-commande?article_id={$a->id}", $magasinier)->assertOk()->json();
        $this->assertSame([$da['numero']], array_column($enCours['demandes'], 'numero'));

        // La responsable approuve, puis enregistre le bon des achats : déjà validé, numéro des achats gardé
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/approuver", [], $responsable)->assertOk();
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/commander", ['fournisseur_id' => $f, 'externe' => true], $responsable)
            ->assertUnprocessable();
        $bc = $this->postJson("/v1/achats/demandes-achat/{$da['id']}/commander", ['fournisseur_id' => $f, 'externe' => true,
            'numero_achats' => 'ACH-2026-0145', 'date_commande' => now()->subDays(3)->toDateString(),
            'prix' => [['da_ligne_id' => DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $da['id'])->value('id'),
                'prix_unitaire' => 1200]]], $responsable)->assertCreated()->json();
        $this->assertSame(['VALIDEE', true, 'ACH-2026-0145', 1], [$bc['statut'], $bc['externe'], $bc['numero_achats'], $bc['liens_crees']]);
        $this->assertSame('COMMANDEE', DB::table('achats.demandes_achat')->where('id', $da['id'])->value('statut'));

        // Le magasinier est prévenu (livraison attendue, sa demande est commandée) et voit ce qui arrive, sans prix
        $types = $this->types($magasinier);
        $this->assertContains('LIVRAISON_ATTENDUE', $types);
        $this->assertContains('DA_COMMANDEE', $types);
        $this->assertNotContains('COMMANDE_A_VALIDER', $this->types($responsable));
        $enCours = $this->getJson("/v1/achats/en-commande?article_ids={$a->id}&site_id={$this->site->id}", $magasinier)->assertOk()->json();
        $this->assertSame([], $enCours['demandes']);
        $this->assertCount(1, $enCours['commandes']);
        $this->assertSame(['ACH-2026-0145', 30], [$enCours['commandes'][0]['numero_achats'], $enCours['commandes'][0]['reste']]);
        $this->assertArrayNotHasKey('prix_unitaire', $enCours['commandes'][0]);
        $this->getJson('/v1/achats/commandes?recherche=ACH-2026-0145', $responsable)->assertOk()->assertJsonPath('elements.0.id', $bc['id']);

        // Prix masqués pour la logistique ; visibles avec « achats.prix.voir »
        $this->getJson("/v1/achats/commandes/{$bc['id']}", $magasinier)->assertOk()
            ->assertJsonPath('montant', null)->assertJsonPath('lignes.0.prix_unitaire', null)->assertJsonPath('numero_achats', 'ACH-2026-0145');
        $this->assertNull($bc['montant']);
        $finances = $this->connecterAvec(['achats.consulter', 'achats.prix.voir'], [$this->site]);
        $this->assertEquals(1200, $this->getJson("/v1/achats/commandes/{$bc['id']}", $finances)->assertOk()->json('lignes.0.prix_unitaire'));

        // Le même bon des achats ne s'enregistre pas deux fois
        $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $f, 'objet' => 'Doublon',
            'externe' => true, 'numero_achats' => 'ACH-2026-0145', 'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $responsable)
            ->assertStatus(409);
        // Sans le droit de valider : pas d'enregistrement « déjà validé »
        $acheteur = $this->connecterAvec(['achats.consulter', 'achats.commandes.saisir'], [$this->site]);
        $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $f, 'objet' => 'Sans droit',
            'externe' => true, 'numero_achats' => 'ACH-X', 'lignes' => [['article_id' => $a->id, 'quantite' => 1]]], $acheteur)
            ->assertForbidden();

        // Réception sur le bon : plus rien en commande
        $ligneBc = $bc['lignes'][0]['id'];
        $this->postJson("/v1/achats/commandes/{$bc['id']}/reception", ['numero_bl' => 'BL-ACH', 'lignes' => [['ligne_id' => $ligneBc, 'quantite' => 30]]],
            $magasinier)->assertCreated();
        $this->assertSame([], $this->getJson("/v1/achats/en-commande?article_id={$a->id}", $magasinier)->json('commandes'));
    }

    public function test_demande_saisie_librement_puis_corrigee_avant_approbation(): void
    {
        $this->preparerStock();
        $magasinier = $this->connecterAvec(['achats.consulter', 'achats.da.saisir', 'stock.consulter'], [$this->site]);
        $collegue = $this->connecterAvec(['achats.consulter', 'achats.da.saisir'], [$this->site]);
        $responsable = $this->connecterAvec(['achats.consulter', 'achats.da.approuver'], [$this->site]);
        [$a1, $a2, $a3] = [$this->article(), $this->article(), $this->article()];

        // Saisie libre (sans seuils), puis correction par l'auteur : une ligne retirée, une ajoutée, une quantité changée
        $da = $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Achat ponctuel politique sécurité',
            'lignes' => [['article_id' => $a1->id, 'quantite' => 4], ['article_id' => $a2->id, 'quantite' => 2]]], $magasinier)->assertCreated()->json();
        $m = $this->patchJson("/v1/achats/demandes-achat/{$da['id']}", ['priorite' => 'URGENTE',
            'lignes' => [['article_id' => $a1->id, 'quantite' => 6], ['article_id' => $a3->id, 'quantite' => 1, 'prix_estime' => 15000]]], $magasinier)
            ->assertOk()->json();
        $this->assertSame([$a1->id, $a3->id], array_column($m['lignes'], 'article_id'));
        $this->assertEquals(6, $m['lignes'][0]['quantite']);
        $this->assertSame('URGENTE', $m['priorite']);

        // L'approbateur peut ajuster ; un autre magasinier non
        $this->patchJson("/v1/achats/demandes-achat/{$da['id']}", ['lignes' => [['article_id' => $a1->id, 'quantite' => 5]]], $responsable)->assertOk();
        $this->patchJson("/v1/achats/demandes-achat/{$da['id']}", ['objet' => 'Autre objet'], $collegue)->assertForbidden();
        // Une ligne au moins
        $this->patchJson("/v1/achats/demandes-achat/{$da['id']}", ['lignes' => []], $magasinier)->assertUnprocessable();

        // Approuvée : plus modifiable
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/approuver", [], $responsable)->assertOk();
        $this->patchJson("/v1/achats/demandes-achat/{$da['id']}", ['objet' => 'Trop tard'], $magasinier)->assertStatus(400);
    }

    public function test_relance_des_demandes_approuvees_sans_bon(): void
    {
        $this->preparerStock();
        $magasinier = $this->connecterAvec(['achats.consulter', 'achats.da.saisir', 'stock.consulter'], [$this->site]);
        $responsable = $this->connecterAvec(['achats.consulter', 'achats.da.approuver', 'achats.commandes.saisir'], [$this->site]);
        $a = $this->article();
        $da = $this->postJson('/v1/achats/demandes-achat', ['site_id' => $this->site->id, 'objet' => 'Câble en attente',
            'lignes' => [['article_id' => $a->id, 'quantite' => 5]]], $magasinier)->assertCreated()->json();
        $this->postJson("/v1/achats/demandes-achat/{$da['id']}/approuver", [], $responsable)->assertOk();
        DB::table('achats.demandes_achat')->where('id', $da['id'])->update(['traitee_le' => now()->subDays(10)]);

        app(Alertes::class)->executer();
        $this->assertContains('DA_SANS_COMMANDE', $this->types($magasinier));
        $this->assertContains('DA_SANS_COMMANDE', $this->types($responsable));
        // Une seule fois par semaine
        $avant = DB::table('notifications.notifications')->where('type', 'DA_SANS_COMMANDE')->count();
        app(Alertes::class)->executer();
        $this->assertSame($avant, DB::table('notifications.notifications')->where('type', 'DA_SANS_COMMANDE')->count());
    }
}
