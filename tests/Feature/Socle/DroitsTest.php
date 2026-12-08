<?php

namespace Tests\Feature\Socle;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Droits;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OutilsSocle;
use Tests\TestCase;

/** Module Socle : rôle + périmètre de sites (liste, tous les sites, intérim) et profil /moi. */
class DroitsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerSocle();
    }

    public function test_un_responsable_est_limite_a_ses_sites(): void
    {
        [$pn, $dol, $oyo] = [$this->creerSite(), $this->creerSite(), $this->creerSite()];
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole(['essai.stock.consulter', 'essai.stock.saisir']), [$pn, $dol]);

        $moi = $this->getJson('/v1/moi', $this->entetes($this->jeton($u->identifiant)))->assertOk()->json();
        $saisir = $moi['permissions']['essai.stock.saisir'];
        sort($saisir);
        $attendu = [$pn->id, $dol->id];
        sort($attendu);
        $this->assertSame($attendu, $saisir);
        $this->assertFalse($moi['tous_sites']);
        $this->assertEqualsCanonicalizing([$pn->code, $dol->code], array_column($moi['sites'], 'code'));
        $this->assertNotContains($oyo->code, array_column($moi['sites'], 'code'));
    }

    public function test_tous_les_sites_inclut_les_sites_crees_ensuite(): void
    {
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole(['essai.stock.consulter']), '*');
        $nouveau = $this->creerSite();

        $moi = $this->getJson('/v1/moi', $this->entetes($this->jeton($u->identifiant)))->json();
        $this->assertTrue($moi['tous_sites']);
        $this->assertSame('*', $moi['permissions']['essai.stock.consulter']);
        $this->assertContains($nouveau->code, array_column($moi['sites'], 'code'));
    }

    public function test_un_interim_expire_tout_seul(): void
    {
        $site = $this->creerSite();
        $role = $this->creerRole(['essai.stock.saisir']);
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $role, [$site], today()->subDays(10)->toDateString(), today()->subDay()->toDateString());
        $this->assertFalse(Droits::calculer($u->id)->a('essai.stock.saisir'));

        $this->donnerRole($u, $role, [$site], null, today()->addWeek()->toDateString());
        $this->assertTrue(Droits::calculer($u->id)->aSurSite('essai.stock.saisir', $site->id));

        // Dans 8 jours, l'intérim est terminé
        $this->assertFalse(Droits::calculer($u->id, today()->addDays(8))->a('essai.stock.saisir'));
    }

    public function test_le_serveur_refuse_un_site_hors_perimetre(): void
    {
        [$pn, $oyo] = [$this->creerSite(), $this->creerSite()];
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole(['essai.stock.saisir']), [$pn]);
        $droits = Droits::calculer($u->id);

        $droits->exigerSite('essai.stock.saisir', $pn->id);                 // pas d'erreur
        try {
            $droits->exigerSite('essai.stock.saisir', $oyo->id);
            $this->fail('Le site hors périmètre aurait dû être refusé.');
        } catch (ErreurMetier $e) {
            $this->assertSame('SITE_NON_AUTORISE', $e->codeErreur);
            $this->assertSame(403, $e->statut);
        }
    }

    public function test_l_administrateur_a_les_droits_d_administration_mais_pas_de_saisie(): void
    {
        $moi = $this->getJson('/v1/moi', $this->entetes($this->jeton($this->admin, self::MDP_ADMIN)))->json();
        $this->assertArrayHasKey('admin.affectations.gerer', $moi['permissions']);
        $this->assertArrayHasKey('referentiels.sites.gerer', $moi['permissions']);
        $this->assertArrayNotHasKey('essai.stock.saisir', $moi['permissions']);
        $this->assertSame('ADMIN', $moi['affectations'][0]['role_code']);
    }
}
