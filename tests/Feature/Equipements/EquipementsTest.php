<?php

namespace Tests\Feature\Equipements;

use App\Commun\Dates;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Équipements installés : lieux, pose d'un appareil sorti du magasin, dépose avec retour, remplacement, parcours. */
class EquipementsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $technicien;

    private \App\Modules\Catalogue\Models\Article $ont;

    private string $n;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->technicien = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'equipements.consulter', 'equipements.gerer',
            'equipements.lieux.gerer'], [$this->site]);
        $this->ont = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $this->n = $this->code('SN');
        $this->entree([['article_id' => $this->ont->id, 'quantite' => 3, 'series' => ["{$this->n}1", "{$this->n}2", "{$this->n}3"]]])->assertCreated();
    }

    private function lieu(string $type = 'CLIENT', array $champs = []): array
    {
        return $this->postJson('/v1/equipements/lieux', ['code' => $this->code('cli '), 'nom' => 'Hôtel Olympic Palace', 'type_lieu' => $type,
            'site_id' => $this->site->id, 'client' => 'Olympic Palace SA', 'reference_contrat' => 'FTTH-2026-118', ...$champs],
            $this->technicien)->assertCreated()->json();
    }

    private function sortir(string ...$suffixes): void
    {
        $this->sortie([['article_id' => $this->ont->id, 'quantite' => count($suffixes), 'series' => array_map(fn ($s) => $this->n.$s, $suffixes)]],
            ['beneficiaire' => 'Équipe installation FTTH'])->assertCreated();
    }

    private function poser(array $lieu, string $suffixe): TestResponse
    {
        return $this->postJson('/v1/equipements/poses', ['lieu_id' => $lieu['id'], 'article_id' => $this->ont->id,
            'numero_serie' => strtolower($this->n.$suffixe)], $this->technicien);
    }

    private function statutSerie(string $suffixe): string
    {
        return $this->getJson("/v1/stock/series?recherche={$this->n}{$suffixe}", $this->technicien)->json('elements.0.statut');
    }

    public function test_pose_d_un_appareil_sorti_du_magasin(): void
    {
        $lieu = $this->lieu();
        $this->assertStringStartsWith('CLI-', $lieu['code']);
        $this->poser($lieu, '1')->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_PAS_SORTIE');     // encore en stock

        $this->sortir('1');
        $pose = $this->poser($lieu, '1')->assertCreated()->json();
        $this->assertSame(['EN_SERVICE', "{$this->n}1"], [$pose['statut'], $pose['numero_serie']]);
        $this->assertStringStartsWith("BS-{$this->site->code}-", $pose['bon_sortie']);         // retrouvé automatiquement

        $autre = $this->lieu('SITE_TECHNIQUE', ['nom' => 'Pylône Mfilou']);
        $this->poser($autre, '1')->assertStatus(409)->assertJsonPath('erreur.code', 'SERIE_DEJA_POSEE');
        $this->poser($lieu, '9')->assertStatus(400)->assertJsonPath('erreur.code', 'SERIE_INCONNUE');

        $detail = $this->getJson("/v1/equipements/lieux/{$lieu['id']}", $this->technicien)->assertOk()->json();
        $this->assertSame(1, $detail['nb_equipements']);
        $this->assertSame(["{$this->n}1"], array_column($detail['en_service'], 'numero_serie'));
        $this->patchJson("/v1/equipements/lieux/{$lieu['id']}", ['actif' => false], $this->technicien)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'LIEU_EQUIPE');
    }

    public function test_depose_avec_retour_au_magasin_en_quarantaine(): void
    {
        $lieu = $this->lieu();
        $q = $this->emplacement('ESQ', ['type_emplacement' => 'QUARANTAINE']);
        $this->sortir('1');
        $pose = $this->poser($lieu, '1')->json();

        $depose = $this->postJson("/v1/equipements/poses/{$pose['id']}/deposer", ['motif_depose' => 'PANNE', 'etat_retour' => 'DEFECTUEUX',
            'commentaire' => 'Plus de synchronisation optique', 'retour_magasin' => true, 'emplacement_id' => $q['id']], $this->technicien)
            ->assertOk()->json();
        $this->assertSame(['DEPOSE', 'PANNE'], [$depose['statut'], $depose['motif_depose']]);
        $this->assertStringStartsWith("BE-{$this->site->code}-", $depose['bon_retour']);
        $this->assertSame('EN_STOCK', $this->statutSerie('1'));
        $this->assertEquals(1, $this->enStock($this->ont, $q['id']));            // revenu en quarantaine, pas réutilisable tel quel

        $this->postJson("/v1/equipements/poses/{$pose['id']}/deposer", ['motif_depose' => 'PANNE', 'etat_retour' => 'HS'], $this->technicien)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'DEJA_DEPOSE');
        try {
            DB::transaction(fn () => DB::table('equipements.poses')->where('id', $pose['id'])->update(['etat_retour' => 'BON']));
            $this->fail('Une pose terminée ne doit plus changer.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_remplacement_et_parcours_de_l_appareil(): void
    {
        $lieu = $this->lieu();
        $this->sortir('1', '2');
        $pose = $this->poser($lieu, '1')->json();

        $r = $this->postJson("/v1/equipements/poses/{$pose['id']}/remplacer", ['numero_serie' => "{$this->n}2", 'etat_retour' => 'HS',
            'commentaire' => 'Foudre'], $this->technicien)->assertCreated()->json();
        $this->assertSame(['DEPOSE', 'REMPLACEMENT', $r['nouvelle']['id']], [$r['ancienne']['statut'], $r['ancienne']['motif_depose'],
            $r['ancienne']['remplacee_par_id']]);
        $this->assertSame(['EN_SERVICE', "{$this->n}2"], [$r['nouvelle']['statut'], $r['nouvelle']['numero_serie']]);
        $this->assertSame('SORTI', $this->statutSerie('1'));          // HS, non rapporté au magasin

        // L'appareil 1 peut être reposé ailleurs plus tard (après réparation, par exemple) : son parcours garde tout
        $ailleurs = $this->lieu('AGENCE', ['nom' => 'Agence Poto-Poto']);
        $this->poser($ailleurs, '1')->assertCreated();
        $parcours = $this->getJson("/v1/equipements/parcours?article_id={$this->ont->id}&numero={$this->n}1", $this->technicien)->json('poses');
        $this->assertSame([$ailleurs['code'], $lieu['code']], array_column($parcours, 'lieu'));

        $this->assertSame(1, $this->getJson("/v1/equipements/poses?lieu_id={$lieu['id']}&statut=EN_SERVICE", $this->technicien)->json('total'));
    }

    public function test_controles_et_perimetre(): void
    {
        $lieu = $this->lieu();
        $this->postJson('/v1/equipements/lieux', ['code' => $lieu['code'], 'nom' => 'Doublon', 'type_lieu' => 'CLIENT', 'site_id' => $this->site->id],
            $this->technicien)->assertStatus(409)->assertJsonPath('erreur.code', 'LIEU_EXISTANT');
        $this->sortir('1');
        $this->postJson('/v1/equipements/poses', ['lieu_id' => $lieu['id'], 'article_id' => $this->ont->id, 'numero_serie' => "{$this->n}1",
            'date_pose' => Dates::aujourdhui()->addDay()->toDateString()], $this->technicien)->assertStatus(400)->assertJsonPath('erreur.code', 'DATE_FUTURE');

        $ailleurs = $this->connecterAvec(['equipements.consulter', 'equipements.gerer'], [$this->creerSite()]);
        $this->getJson("/v1/equipements/lieux/{$lieu['id']}", $ailleurs)->assertNotFound();
        $this->postJson('/v1/equipements/poses', ['lieu_id' => $lieu['id'], 'article_id' => $this->ont->id, 'numero_serie' => "{$this->n}1"], $ailleurs)
            ->assertNotFound();
    }
}
