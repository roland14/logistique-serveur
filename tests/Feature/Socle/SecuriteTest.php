<?php

namespace Tests\Feature\Socle;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Sécurité : en-têtes, limite des tentatives de connexion, pièces jointes jamais exécutées, injections SQL sans effet. */
class SecuriteTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_en_tetes_de_securite(): void
    {
        $this->preparerStock();
        $r = $this->getJson('/v1/moi', $this->mag)->assertOk();
        $r->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString("default-src 'none'", $r->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('no-store', $r->headers->get('Cache-Control'));
    }

    public function test_trop_de_tentatives_de_connexion_depuis_une_ip(): void
    {
        config(['socle.limites_tests' => true, 'socle.limite_connexion_minute' => 3]);
        Cache::store(config('socle.memoire_magasin', 'file'))->flush();
        foreach (range(1, 3) as $i) {
            $this->postJson('/v1/auth/connexion', ['identifiant' => "inconnu{$i}", 'mot_de_passe' => 'faux-mot-1'])->assertStatus(401);
        }
        $this->postJson('/v1/auth/connexion', ['identifiant' => 'inconnu4', 'mot_de_passe' => 'faux-mot-1'])
            ->assertStatus(429)->assertJsonPath('erreur.code', 'TROP_DE_TENTATIVES');
        Cache::store(config('socle.memoire_magasin', 'file'))->flush();
    }

    public function test_piece_jointe_piegee_jamais_ouverte_comme_page(): void
    {
        $this->preparerStock();
        $u = $this->connecterAvec(['achats.consulter'], [$this->site]);
        $f = DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('SEC'), 'nom' => 'Essai sécurité'], 'id');
        $piege = UploadedFile::fake()->createWithContent('note.txt', '<html><body><script>alert(document.cookie)</script></body></html>');
        $id = $this->post('/v1/fichiers', ['entite' => 'fournisseur', 'entite_id' => $f, 'fichier' => $piege], $u)->assertCreated()->json('id');
        $r = $this->get("/v1/fichiers/{$id}/contenu", $u)->assertOk();
        $this->assertSame('application/octet-stream', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('attachment', (string) $r->headers->get('Content-Disposition'));
    }

    public function test_injection_sql_sans_effet(): void
    {
        $this->preparerStock();
        $avant = DB::table('catalogue.articles')->count();
        foreach (["'; drop table catalogue.articles; --", "x' or '1'='1", '%_\\', "1) union select mot_de_passe from socle.utilisateurs --"] as $piege) {
            $this->getJson('/v1/catalogue/articles?recherche='.urlencode($piege), $this->mag)->assertOk();
            $this->getJson('/v1/catalogue/articles/choix?recherche='.urlencode($piege), $this->mag)->assertOk()->assertJsonCount(0, 'elements');
            $this->getJson('/v1/recherche?q='.urlencode($piege), $this->mag)->assertOk();
        }
        $this->assertSame($avant, DB::table('catalogue.articles')->count());
    }
}
