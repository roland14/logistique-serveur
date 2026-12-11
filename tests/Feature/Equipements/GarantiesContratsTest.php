<?php

namespace Tests\Feature\Equipements;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Garanties ouvertes à la réception, retours sous garantie, contrats (préavis, renouvellement, résiliation, alertes). */
class GarantiesContratsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $gestion;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->gestion = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'equipements.consulter', 'equipements.garanties.gerer',
            'equipements.contrats.gerer', 'equipements.lieux.gerer', 'achats.consulter', 'achats.retours.saisir', 'achats.fournisseurs.gerer'],
            [$this->site]);
    }

    private function jour(int $decalage = 0): string
    {
        return Dates::aujourdhui()->addDays($decalage)->toDateString();
    }

    private function fournisseur(string $nom): array
    {
        return $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('esf'), 'nom' => $nom], $this->gestion)->assertCreated()->json();
    }

    private function etat(string $articleId, string $numero): array
    {
        return $this->getJson('/v1/equipements/garanties/etat?'.http_build_query(['article_id' => $articleId, 'numero' => $numero]), $this->gestion)
            ->assertOk()->json();
    }

    public function test_garantie_ouverte_a_la_reception_et_retour_sous_garantie(): void
    {
        $nom = 'Huawei Congo '.$this->code('');
        $four = $this->fournisseur($nom);
        $ont = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $sansDuree = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $this->putJson("/v1/equipements/durees-garantie/{$ont->id}", ['mois' => 24, 'conditions' => 'Échange standard'], $this->gestion)->assertOk();
        $this->putJson('/v1/equipements/durees-garantie/'.$this->article()->id, ['mois' => 12], $this->gestion)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ARTICLE_SANS_SERIE');

        $n = 'SN'.$this->code('');
        $this->entree([['article_id' => $ont->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]],
            ['article_id' => $sansDuree->id, 'quantite' => 1, 'series' => ["{$n}9"]]], ['fournisseur' => $nom, 'numero_bl' => 'BL-7'], $this->gestion)
            ->assertCreated();

        $e = $this->etat($ont->id, "{$n}1");
        $this->assertTrue($e['sous_garantie']);
        $this->assertSame(Dates::aujourdhui()->addMonthsNoOverflow(24)->subDay()->toDateString(), $e['fin']);
        $this->assertSame([$four['id'], 'RECEPTION', 'FOURNISSEUR'], [$e['garanties'][0]['fournisseur_id'], $e['garanties'][0]['origine'],
            $e['garanties'][0]['type_garantie']]);
        $this->assertFalse($this->etat($sansDuree->id, "{$n}9")['sous_garantie']);
        $this->assertTrue($this->getJson("/v1/equipements/parcours?article_id={$ont->id}&numero={$n}1", $this->gestion)->assertOk()
            ->json('garantie.sous_garantie'));

        // Retour sous garantie : accepté pour l'appareil garanti, refusé pour l'autre sauf accord du fournisseur
        $retour = fn (string $articleId, string $numero, bool $forcer = false) => $this->postJson('/v1/achats/retours', ['site_id' => $this->site->id,
            'fournisseur_id' => $four['id'], 'motif' => 'GARANTIE', 'description' => 'Ne s\'allume plus', 'forcer_garantie' => $forcer,
            'lignes' => [['article_id' => $articleId, 'quantite' => 1, 'series' => [$numero]]]], $this->gestion);
        $retour($ont->id, "{$n}1")->assertCreated();
        $retour($sansDuree->id, "{$n}9")->assertStatus(400)->assertJsonPath('erreur.code', 'HORS_GARANTIE');
        $retour($sansDuree->id, "{$n}9", true)->assertCreated();

        // Garantie annulée, puis extension saisie à la main
        $g2 = $this->etat($ont->id, "{$n}2")['garanties'][0]['id'];
        $this->postJson("/v1/equipements/garanties/{$g2}/annuler", ['motif' => 'Mauvais lot'], $this->gestion)->assertOk();
        $this->assertFalse($this->etat($ont->id, "{$n}2")['sous_garantie']);
        $this->postJson('/v1/equipements/garanties', ['article_id' => $ont->id, 'numero_serie' => "{$n}2", 'type_garantie' => 'EXTENSION',
            'date_debut' => $this->jour(), 'date_fin' => $this->jour(365), 'reference' => 'EXT-55'], $this->gestion)
            ->assertCreated()->assertJsonPath('sous_garantie', true);
        $this->assertContains("{$n}2", array_column($this->getJson("/v1/equipements/garanties?statut=EN_COURS&article_id={$ont->id}", $this->gestion)
            ->assertOk()->json(), 'numero_serie'));

        // Une garantie ne se modifie pas en base
        $this->expectException(QueryException::class);
        DB::table('equipements.garanties')->where('id', $g2)->update(['annulee' => false]);
    }

    public function test_contrats_preavis_renouvellement_resiliation_et_alertes(): void
    {
        $presta = $this->fournisseur('Ericsson Services Congo');
        $lieu = $this->postJson('/v1/equipements/lieux', ['code' => $this->code('nod '), 'nom' => 'Nœud optique Bacongo', 'type_lieu' => 'SITE_TECHNIQUE',
            'site_id' => $this->site->id], $this->gestion)->assertCreated()->json();
        $contrat = fn (int $finDans, int $preavis, array $champs = []) => $this->postJson('/v1/equipements/contrats', ['site_id' => $this->site->id,
            'fournisseur_id' => $presta['id'], 'objet' => 'Maintenance des équipements optiques', 'type_contrat' => 'MAINTENANCE',
            'date_debut' => $this->jour(-300), 'date_fin' => $this->jour($finDans), 'preavis_jours' => $preavis, 'reconduction_tacite' => true,
            'montant_annuel' => 12000000, 'lieu_ids' => [$lieu['id']], ...$champs], $this->gestion);

        $k1 = $contrat(20, 30)->assertCreated()->json();
        $this->assertStringStartsWith("CT-{$this->site->code}-", $k1['numero']);
        $this->assertSame(['PREAVIS_DEPASSE', 1, $this->jour(-10)], [$k1['etat'], count($k1['lieux']), $k1['date_limite_preavis']]);
        $k2 = $contrat(90, 30)->assertCreated()->json();
        $this->assertSame('EN_COURS', $k2['etat']);
        $k3 = $contrat(40, 30)->assertCreated()->json();
        $this->assertSame('A_DECIDER', $k3['etat']);                          // limite de préavis dans 10 jours
        $aTraiter = array_column($this->getJson("/v1/equipements/contrats?a_traiter=1&site_id={$this->site->id}", $this->gestion)->json(), 'id');
        $this->assertEqualsCanonicalizing([$k1['id'], $k3['id']], $aTraiter);

        $autreSite = $this->creerSite();
        $ailleurs = $this->postJson('/v1/equipements/lieux', ['code' => $this->code('nod '), 'nom' => 'Ailleurs', 'type_lieu' => 'AUTRE',
            'site_id' => $autreSite->id], $this->connecterAvec(['equipements.lieux.gerer', 'equipements.consulter'], [$autreSite]))->json();
        $contrat(100, 0, ['lieu_ids' => [$ailleurs['id']]])->assertStatus(400)->assertJsonPath('erreur.code', 'LIEU_INVALIDE');

        $this->postJson("/v1/equipements/contrats/{$k1['id']}/renouveler", ['date_fin' => $this->jour(10)], $this->gestion)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'ECHEANCE_INVALIDE');
        $this->postJson("/v1/equipements/contrats/{$k1['id']}/renouveler", ['date_fin' => $this->jour(385), 'montant_annuel' => 12600000], $this->gestion)
            ->assertOk()->assertJsonPath('etat', 'EN_COURS')->assertJsonPath('date_fin', $this->jour(385));

        $resilie = $this->postJson("/v1/equipements/contrats/{$k2['id']}/resilier", ['date_effet' => $this->jour(90), 'motif' => 'Reprise en interne'],
            $this->gestion)->assertOk()->json();
        $this->assertSame(['RESILIE', true], [$resilie['statut'], $resilie['preavis_respecte']]);
        $this->patchJson("/v1/equipements/contrats/{$k2['id']}", ['objet' => 'Autre'], $this->gestion)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'CONTRAT_RESILIE');

        // Alerte du matin : le contrat à décider prévient son responsable
        $this->artisan('notifications:alertes')->assertSuccessful();
        $alertes = collect($this->getJson('/v1/notifications', $this->gestion)->json('elements'))->where('type', 'CONTRAT_ECHEANCE');
        $this->assertSame([$k3['id']], $alertes->pluck('entite_id')->values()->all());
    }
}
