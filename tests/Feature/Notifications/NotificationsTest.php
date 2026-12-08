<?php

namespace Tests\Feature\Notifications;

use App\Commun\Dates;
use App\Modules\Socle\Models\Direction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Notifications : déclenchées par les actions (journal), alertes du matin sans doublon, lecture, périmètre. */
class NotificationsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    /** Types des notifications de cet utilisateur (les plus récentes d'abord). */
    private function types(array $entetes, bool $nonLues = false): array
    {
        return array_column($this->getJson('/v1/notifications'.($nonLues ? '?non_lues=1' : ''), $entetes)->assertOk()->json('elements'), 'type');
    }

    public function test_demande_approbateurs_demandeur_et_magasin(): void
    {
        $demandeur = $this->connecterAvec(['demandes.consulter', 'demandes.saisir', 'stock.consulter'], [$this->site]);
        $approbateur = $this->connecterAvec(['demandes.consulter', 'demandes.approuver', 'stock.consulter'], [$this->site]);
        $ailleurs = $this->connecterAvec(['demandes.consulter', 'demandes.approuver'], [$this->creerSite()]);
        $direction = Direction::create(['code' => $this->code('ESD'), 'nom' => 'Direction technique'])->refresh();
        $a = $this->article();

        $d = $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $direction->id, 'demandeur' => 'M. Okemba',
            'objet' => 'Réparation fibre Mfilou', 'priorite' => 'URGENTE', 'lignes' => [['article_id' => $a->id, 'quantite' => 2]]],
            $demandeur)->assertCreated()->json();

        $liste = $this->getJson('/v1/notifications', $approbateur)->assertOk()->json('elements');
        $this->assertSame(['DEMANDE_A_APPROUVER'], array_column($liste, 'type'));
        $this->assertSame(['URGENT', 'demande', $d['id'], false], [$liste[0]['niveau'], $liste[0]['entite'], $liste[0]['entite_id'], $liste[0]['lue']]);
        $this->assertStringContainsString($d['numero'], $liste[0]['titre']);
        $this->assertSame([], $this->types($demandeur));               // on ne se prévient pas soi-même
        $this->assertSame([], $this->types($ailleurs));                // un autre site n'est pas concerné
        $this->getJson('/v1/notifications/compteur', $approbateur)->assertOk()->assertExactJson(['non_lues' => 1, 'urgentes' => 1]);

        $this->postJson("/v1/demandes/{$d['id']}/approuver", [], $approbateur)->assertOk();
        $this->assertSame(['DEMANDE_APPROUVEE'], $this->types($demandeur));
        $this->assertContains('DEMANDE_A_SERVIR', $this->types($this->mag));      // le magasin doit servir
        $this->assertNotContains('DEMANDE_A_SERVIR', $this->types($approbateur)); // l'approbateur n'a pas « sortie »
    }

    public function test_lecture_perimetre_et_contenu_immuable(): void
    {
        $collegue = $this->connecterAvec(self::TOUS_DROITS_STOCK, [$this->site]);
        $a = $this->article();
        $bon = $this->entree([['article_id' => $a->id, 'quantite' => 5]], [], $collegue)->assertCreated()->json();
        $this->postJson("/v1/stock/bons/{$bon['id']}/annuler", ['motif' => 'Mauvais article'], $this->mag)->assertOk();

        // L'auteur du bon apprend qu'il a été annulé, et pourquoi
        $n = $this->getJson('/v1/notifications?non_lues=1', $collegue)->assertOk()->json('elements.0');
        $this->assertSame(['BON_ANNULE', 'ALERTE', 'Mauvais article'], [$n['type'], $n['niveau'], $n['message']]);
        $this->assertSame([], $this->types($this->mag));

        // Chacun ne voit et ne marque que les siennes
        $this->postJson("/v1/notifications/{$n['id']}/lue", [], $this->mag)->assertNotFound();
        $lue = $this->postJson("/v1/notifications/{$n['id']}/lue", [], $collegue)->assertOk()->json();
        $this->assertTrue($lue['lue']);
        $this->assertSame([], $this->types($collegue, nonLues: true));
        $this->postJson('/v1/notifications/tout-lire', [], $collegue)->assertOk()->assertJsonPath('marquees', 0);

        // Le contenu ne se modifie pas en base
        $this->expectException(QueryException::class);
        DB::table('notifications.notifications')->where('id', $n['id'])->update(['titre' => 'Autre chose']);
    }

    public function test_transfert_previent_le_site_d_arrivee_puis_l_expediteur(): void
    {
        $arrivee = $this->creerSite();
        $recepteur = $this->connecterAvec(['stock.consulter', 'stock.transfert.recevoir'], [$arrivee]);
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]])->assertCreated();
        $t = $this->postJson('/v1/stock/transferts', ['site_depart_id' => $this->site->id, 'site_arrivee_id' => $arrivee->id,
            'lignes' => [['article_id' => $a->id, 'quantite' => 5]]], $this->mag)->assertCreated()->json();

        $n = $this->getJson('/v1/notifications', $recepteur)->assertOk()->json('elements.0');
        $this->assertSame(['TRANSFERT_EN_ROUTE', $t['id'], $arrivee->code], [$n['type'], $n['entite_id'], $n['site']]);
        $this->assertNotContains('TRANSFERT_EN_ROUTE', $this->types($this->mag));    // le site de départ n'est pas « à recevoir »
    }

    public function test_alertes_du_matin_sans_doublon(): void
    {
        $chef = $this->connecterAvec(['stock.consulter', 'stock.seuils.gerer', 'stock.ajustement.saisir'], [$this->site]);
        $a = $this->article();
        $lot = $this->article('U', ['mode_suivi' => 'LOT', 'perissable' => true]);
        $this->entree([['article_id' => $a->id, 'quantite' => 3],
            ['article_id' => $lot->id, 'quantite' => 4, 'lot' => 'L-'.$this->code(''),
                'date_peremption' => Dates::aujourdhui()->addDays(10)->toDateString()]])->assertCreated();
        $this->putJson('/v1/stock/seuils', ['site_id' => $this->site->id, 'article_id' => $a->id, 'minimum' => 10, 'maximum' => 30], $this->mag)
            ->assertOk();

        $this->artisan('notifications:alertes')->assertSuccessful();
        $this->artisan('notifications:alertes')->assertSuccessful();         // relancée : personne n'est prévenu deux fois

        $liste = $this->getJson('/v1/notifications', $chef)->assertOk()->json('elements');
        $types = array_column($liste, 'type');
        sort($types);
        $this->assertSame(['PEREMPTION', 'STOCK_SOUS_MINIMUM'], $types);
        $seuil = collect($liste)->firstWhere('type', 'STOCK_SOUS_MINIMUM');
        $this->assertStringContainsString($a->reference, $seuil['message']);
        $this->assertStringContainsString($this->site->code, $seuil['titre']);
    }
}
