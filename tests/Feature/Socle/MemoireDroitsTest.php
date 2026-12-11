<?php

namespace Tests\Feature\Socle;

use App\Modules\Socle\Models\SessionConnexion;
use App\Modules\Socle\Securite\Memoire;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Mémoire courte des sessions et des droits (moins d'allers-retours vers la base) et mesure des requêtes. */
class MemoireDroitsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_les_droits_sont_gardes_puis_oublies(): void
    {
        config(['socle.memoire_tests' => true, 'socle.memoire_magasin' => 'array']);
        $this->preparerStock();
        $u = $this->connecterAvec(['achats.consulter'], [$this->site]);

        $r = $this->getJson('/v1/achats/commandes', $u)->assertOk();
        $this->assertStringContainsString('db;dur=', (string) $r->headers->get('Server-Timing'));
        $jeton = substr($u['Authorization'], 7);
        $moi = SessionConnexion::where('empreinte_acces', hash('sha256', $jeton))->value('utilisateur_id');

        // Droit retiré directement en base : encore en mémoire...
        DB::table('socle.affectations')->where('utilisateur_id', $moi)->delete();
        $this->getJson('/v1/achats/commandes', $u)->assertOk();

        // ... jusqu'à ce qu'une modification des comptes ou des rôles fasse tout oublier
        Memoire::oublierTout();
        $this->getJson('/v1/achats/commandes', $u)->assertForbidden();
    }

    public function test_une_modification_d_administration_fait_tout_oublier(): void
    {
        config(['socle.memoire_tests' => true, 'socle.memoire_magasin' => 'array']);
        $this->preparerStock();
        $version = Memoire::version();
        $this->postJson('/v1/auth/deconnexion-partout', [], $this->connecterAvec(['achats.consulter'], [$this->site]))->assertNoContent();
        $this->assertGreaterThan($version, Memoire::version());
    }
}
