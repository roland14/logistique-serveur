<?php

namespace Tests\Feature\Socle;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\OutilsSocle;
use Tests\TestCase;

/** Module Socle : sites (visibles selon le périmètre) et directions. */
class ReferentielsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();
        $this->a = $this->entetes($this->jeton($this->admin, self::MDP_ADMIN));
    }

    public function test_creer_et_modifier_un_site(): void
    {
        $code = Str::lower($this->code('ess'));
        $r = $this->postJson('/v1/sites', ['code' => " {$code} ", 'nom' => 'Magasin  Brazzaville', 'localite' => 'Brazzaville'], $this->a)
            ->assertCreated()
            ->assertJsonPath('code', strtoupper($code))
            ->assertJsonPath('nom', 'Magasin Brazzaville')
            ->assertJsonPath('type_site', 'MAGASIN');
        $id = $r->json('id');

        $this->postJson('/v1/sites', ['code' => $code, 'nom' => 'Doublon'], $this->a)->assertStatus(409)->assertJsonPath('erreur.code', 'SITE_EXISTANT');
        $this->postJson('/v1/sites', ['code' => $this->code('ESS'), 'nom' => 'X', 'type_site' => 'GARAGE'], $this->a)->assertStatus(422);
        $this->patchJson("/v1/sites/{$id}", ['code' => 'AUTRE'], $this->a)->assertStatus(422);       // le code ne change pas

        $this->patchJson("/v1/sites/{$id}", ['actif' => false], $this->a)->assertOk()->assertJsonPath('actif', false);
        $actifs = array_column($this->getJson('/v1/sites?actifs_seulement=1', $this->a)->json(), 'id');
        $this->assertNotContains($id, $actifs);
    }

    public function test_un_responsable_ne_voit_que_ses_sites(): void
    {
        [$pn, $oyo] = [$this->creerSite(), $this->creerSite()];
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole(['essai.stock.consulter']), [$pn]);
        $jeton = $this->entetes($this->jeton($u->identifiant));

        $this->assertSame([$pn->id], array_column($this->getJson('/v1/sites', $jeton)->assertOk()->json(), 'id'));
        $this->getJson("/v1/sites/{$pn->id}", $jeton)->assertOk();
        $this->getJson("/v1/sites/{$oyo->id}", $jeton)->assertNotFound();                  // comme s'il n'existait pas
    }

    public function test_directions(): void
    {
        $code = $this->code('ESS');
        $id = $this->postJson('/v1/directions', ['code' => $code, 'nom' => 'Direction de la Transmission'], $this->a)
            ->assertCreated()->json('id');
        $this->postJson('/v1/directions', ['code' => $code, 'nom' => 'Doublon'], $this->a)->assertStatus(409);
        $this->assertContains($id, array_column($this->getJson('/v1/directions', $this->a)->json(), 'id'));

        $this->patchJson("/v1/directions/{$id}", ['actif' => false], $this->a)->assertOk();
        $this->assertNotContains($id, array_column($this->getJson('/v1/directions', $this->a)->json(), 'id'));
        $this->assertContains($id, array_column($this->getJson('/v1/directions?actives_seulement=0', $this->a)->json(), 'id'));
    }
}
