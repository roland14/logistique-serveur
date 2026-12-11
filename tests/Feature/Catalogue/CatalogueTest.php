<?php

namespace Tests\Feature\Catalogue;

use App\Modules\Catalogue\Models\Unite;
use App\Modules\Catalogue\Services\Utilisation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Module Catalogue : unités, familles, articles, codes alternatifs, recherche. */
class CatalogueTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    private const URL = '/v1/catalogue';

    private array $g;        // en-têtes d'un gestionnaire du catalogue

    private string $unite;   // identifiant de l'unité U

    private string $sousFamille;   // chaque article est rangé dans une sous-famille

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole(['catalogue.articles.gerer', 'catalogue.referentiels.gerer']), '*');
        $this->g = $this->entetes($this->jeton($u->identifiant));
        $this->unite = Unite::where('code', 'U')->value('id');
        $fam = $this->postJson(self::URL.'/familles', ['nom' => 'Famille essai '.$this->code('F')], $this->g)->assertCreated()->json();
        $this->sousFamille = $this->postJson(self::URL.'/familles', ['nom' => 'Sous-famille essai', 'parent_id' => $fam['id']], $this->g)
            ->assertCreated()->json('id');
    }

    protected function tearDown(): void
    {
        Utilisation::vider();
        parent::tearDown();
    }

    /** Fournisseur d'essai : un article et un pneu doivent maintenant en avoir un. */
    private function fournisseurEssai(): string
    {
        return DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FE'), 'nom' => 'Fournisseur essai'], 'id');
    }

    private function article(array $champs = []): array
    {
        return $this->postJson(self::URL.'/articles', ['reference' => $this->code('ESSA'), 'designation' => "Article d'essai",
            'unite_id' => $this->unite, 'famille_id' => $this->sousFamille, 'fournisseur_id' => $this->fournisseurEssai(), ...$champs], $this->g)->assertCreated()->json();
    }

    public function test_unites_livrees_et_creation(): void
    {
        $codes = collect($this->getJson(self::URL.'/unites', $this->g)->assertOk()->json())->keyBy('code');
        foreach (['U', 'M', 'KG', 'L', 'BOBINE'] as $c) {
            $this->assertTrue($codes->has($c), "Unité {$c} manquante");
        }
        $this->assertSame(2, $codes['M']['decimales']);

        $code = $this->code('ESU');
        $this->postJson(self::URL.'/unites', ['code' => strtolower($code), 'nom' => 'Tonne', 'decimales' => 3], $this->g)
            ->assertCreated()->assertJsonPath('code', $code);
        $this->postJson(self::URL.'/unites', ['code' => $code, 'nom' => 'Doublon'], $this->g)->assertStatus(409);
    }

    public function test_familles_sur_deux_niveaux(): void
    {
        $fam = $this->postJson(self::URL.'/familles', ['code' => $this->code('ESF'), 'nom' => 'Fibre optique'], $this->g)->json();
        $sous = $this->postJson(self::URL.'/familles', ['code' => $this->code('ESF'), 'nom' => 'Jarretières', 'parent_id' => $fam['id']], $this->g)
            ->assertCreated()->json();
        $this->postJson(self::URL.'/familles', ['code' => $this->code('ESF'), 'nom' => 'Trop profond', 'parent_id' => $sous['id']], $this->g)
            ->assertStatus(400)->assertJsonPath('erreur.code', 'NIVEAU_FAMILLE');
        $this->patchJson(self::URL."/familles/{$fam['id']}", ['parent_id' => $sous['id']], $this->g)->assertStatus(400);

        $arbre = collect($this->getJson(self::URL.'/familles', $this->g)->json())->keyBy('id');
        $this->assertSame(['Jarretières'], array_column($arbre[$fam['id']]['sous_familles'], 'nom'));
    }

    public function test_creer_un_article_normalise_et_journalise(): void
    {
        $ref = Str::lower($this->code('esstj'));
        $a = $this->article(['reference' => "  {$ref} ", 'designation' => '  Jarretière   SC/APC  3 m ', 'code_barres' => '6 001234 567890',
            'codes' => [['code' => "old {$ref}", 'origine' => 'ANCIEN', 'commentaire' => 'Fichier Excel 2026']]]);

        $this->assertSame(strtoupper($ref), $a['reference']);
        $this->assertSame('Jarretière SC/APC 3 m', $a['designation']);
        $this->assertSame('6001234567890', $a['code_barres']);
        $this->assertSame('U', $a['unite']['code']);
        $this->assertSame(['OLD-'.strtoupper($ref)], array_column($a['codes'], 'code'));
        $this->assertDatabaseHas('socle.journal_audit', ['entite' => 'article', 'entite_id' => $a['id'], 'action' => 'CREATION']);
    }

    public function test_un_code_designe_un_seul_article(): void
    {
        $a = $this->article(['codes' => [['code' => $this->code('ESANC')]]]);
        $ancien = $a['codes'][0]['code'];
        foreach ([['reference' => $a['reference']], ['reference' => $ancien], ['codes' => [['code' => $a['reference']]]]] as $corps) {
            $this->postJson(self::URL.'/articles', ['reference' => $this->code('ESSA'), 'designation' => 'Autre', 'unite_id' => $this->unite,
                'famille_id' => $this->sousFamille, 'fournisseur_id' => $this->fournisseurEssai(), ...$corps], $this->g)
                ->assertStatus(409)->assertJsonPath('erreur.code', 'CODE_DEJA_UTILISE')->assertJsonPath('erreur.details.article', $a['reference']);
        }
    }

    public function test_recherche_sans_accents_et_mots_dans_le_desordre(): void
    {
        $marque = $this->code('Hua');
        $fibre = $this->article(['designation' => 'Câble fibre optique 12 brins', 'marque' => $marque]);
        $this->article(['designation' => 'Câble cuivre 4 paires', 'marque' => $marque]);

        $r = $this->getJson(self::URL.'/articles?recherche='.urlencode('FIBRE cable '.strtolower($marque)), $this->g)->assertOk();
        $this->assertSame([$fibre['id']], array_column($r->json('elements'), 'id'));
        $this->assertSame(2, $this->getJson(self::URL.'/articles?recherche='.urlencode("câble {$marque}"), $this->g)->json('total'));
    }

    public function test_une_famille_inclut_ses_sous_familles(): void
    {
        $fam = $this->postJson(self::URL.'/familles', ['code' => $this->code('ESF'), 'nom' => 'Énergie'], $this->g)->json();
        $sous = $this->postJson(self::URL.'/familles', ['code' => $this->code('ESF'), 'nom' => 'Batteries', 'parent_id' => $fam['id']], $this->g)->json();
        $a1 = $this->article(['famille_id' => $fam['id']]);              // famille seule : rangé dans sa sous-famille GÉNÉRAL
        $a2 = $this->article(['famille_id' => $sous['id']]);
        $this->assertNotSame($fam['id'], $a1['famille']['id']);
        $this->assertSame('GÉNÉRAL', $a1['famille']['nom']);
        $ids = array_column($this->getJson(self::URL."/articles?famille_id={$fam['id']}", $this->g)->json('elements'), 'id');
        $this->assertEqualsCanonicalizing([$a1['id'], $a2['id']], $ids);
    }

    public function test_recherche_par_code_douchette(): void
    {
        $ancien = $this->code('ESEC');
        $a = $this->article(['code_barres' => $this->code('99'), 'codes' => [['code' => $ancien, 'origine' => 'ANCIEN']]]);
        foreach ([[strtolower($a['reference']), 'REFERENCE'], [$a['code_barres'], 'CODE_BARRES'], [$ancien, 'ANCIEN']] as [$code, $origine]) {
            $this->getJson(self::URL.'/articles/par-code/'.urlencode($code), $this->g)->assertOk()
                ->assertJsonPath('article.id', $a['id'])->assertJsonPath('correspondance', $origine);
        }
        $this->getJson(self::URL.'/articles/par-code/INCONNU-123-XYZ', $this->g)->assertNotFound()->assertJsonPath('erreur.code', 'CODE_INCONNU');
    }

    public function test_un_article_perissable_est_suivi_par_lot(): void
    {
        $this->postJson(self::URL.'/articles', ['reference' => $this->code('ESP'), 'designation' => 'Colle', 'unite_id' => $this->unite,
            'famille_id' => $this->sousFamille, 'fournisseur_id' => $this->fournisseurEssai(), 'perissable' => true], $this->g)->assertStatus(400)->assertJsonPath('erreur.code', 'PERISSABLE_SANS_LOT');
        $this->assertSame('LOT', $this->article(['perissable' => true, 'mode_suivi' => 'LOT'])['mode_suivi']);
    }

    public function test_desactiver_un_article_le_retire_des_listes(): void
    {
        $a = $this->article();
        $this->patchJson(self::URL."/articles/{$a['id']}", ['actif' => false], $this->g)->assertOk()->assertJsonPath('actif', false);
        $this->assertSame(0, $this->getJson(self::URL.'/articles?recherche='.$a['reference'], $this->g)->json('total'));
        $this->assertSame([$a['id']], array_column(
            $this->getJson(self::URL.'/articles?actif=non&recherche='.$a['reference'], $this->g)->json('elements'), 'id'));
        $this->patchJson(self::URL."/articles/{$a['id']}", ['reference' => 'AUTRE'], $this->g)->assertStatus(422);   // référence figée
    }

    public function test_codes_alternatifs_ajout_et_retrait(): void
    {
        $a = $this->article();
        $code = $this->code('ESFOU');
        $r = $this->postJson(self::URL."/articles/{$a['id']}/codes", ['code' => $code, 'origine' => 'FOURNISSEUR'], $this->g)->assertCreated();
        $codeId = collect($r->json('codes'))->firstWhere('code', $code)['id'];
        $this->assertSame(1, $this->getJson(self::URL.'/articles?recherche='.$code, $this->g)->json('total'));

        $this->deleteJson(self::URL."/articles/{$a['id']}/codes/{$codeId}", [], $this->g)->assertOk()->assertJsonPath('codes', []);
        $this->assertSame(0, $this->getJson(self::URL.'/articles?recherche='.$code, $this->g)->json('total'));
    }

    public function test_un_article_utilise_ne_change_plus_d_unite_ni_de_suivi(): void
    {
        $a = $this->article();
        $metre = Unite::where('code', 'M')->value('id');
        // Les modules suivants (Stock…) déclarent l'utilisation d'un article ; on simule ici des mouvements.
        Utilisation::ajouter(fn (string $id) => $id === $a['id'] ? '12 mouvements de stock' : null);

        $this->patchJson(self::URL."/articles/{$a['id']}", ['unite_id' => $metre], $this->g)
            ->assertStatus(409)->assertJsonPath('erreur.code', 'ARTICLE_UTILISE');
        $this->assertStringContainsString('12 mouvements', $this->patchJson(self::URL."/articles/{$a['id']}", ['mode_suivi' => 'SERIE'], $this->g)
            ->assertStatus(409)->json('erreur.message'));
        $this->patchJson(self::URL."/articles/{$a['id']}", ['designation' => 'Nouveau libellé'], $this->g)->assertOk();
        $this->deleteJson(self::URL."/articles/{$a['id']}", [], $this->g)->assertStatus(409);

        Utilisation::vider();
        $this->deleteJson(self::URL."/articles/{$a['id']}", [], $this->g)->assertNoContent();
        $this->getJson(self::URL."/articles/{$a['id']}", $this->g)->assertNotFound();
    }

    public function test_consultation_ouverte_gestion_reservee(): void
    {
        $a = $this->article();
        $lecteur = $this->entetes($this->jeton($this->creerUtilisateur()->identifiant));
        $this->getJson(self::URL."/articles/{$a['id']}", $lecteur)->assertOk();
        $this->getJson(self::URL.'/articles', $lecteur)->assertOk();
        $this->postJson(self::URL.'/articles', ['reference' => 'X', 'designation' => 'XX', 'unite_id' => $this->unite], $lecteur)->assertForbidden();
        $this->patchJson(self::URL."/articles/{$a['id']}", ['designation' => 'Pirate'], $lecteur)->assertForbidden();
        $this->postJson(self::URL.'/familles', ['code' => 'X', 'nom' => 'X'], $lecteur)->assertForbidden();
    }

    public function test_roles_standards_recoivent_les_permissions_du_catalogue(): void
    {
        $this->artisan('socle:permissions')->assertSuccessful();
        $roles = collect($this->getJson('/v1/admin/roles', $this->entetes($this->jeton($this->admin, self::MDP_ADMIN)))->json())->keyBy('code');
        $this->assertContains('catalogue.referentiels.gerer', $roles['RESP_LOG']['permissions']);
        $this->assertContains('catalogue.articles.gerer', $roles['CHEF_MAG']['permissions']);
        $this->assertNotContains('catalogue.referentiels.gerer', $roles['CHEF_MAG']['permissions']);
    }
}
