<?php

namespace Tests\Feature\Fichiers;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Pièces jointes : ajout, liste, téléchargement, retrait avec motif, droits de l'objet, jamais d'effacement. */
class FichiersTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $bon;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->preparerStock();
        $a = $this->article();
        $this->bon = $this->entree([['article_id' => $a->id, 'quantite' => 5]], ['fournisseur' => 'Ericsson', 'numero_bl' => 'BL-1'])->json();
    }

    private function joindre(string $nom, string $contenu, ?array $entetes = null, string $entite = 'piece', ?string $id = null): TestResponse
    {
        return $this->post('/v1/fichiers', ['entite' => $entite, 'entite_id' => $id ?? $this->bon['id'],
            'fichier' => UploadedFile::fake()->createWithContent($nom, $contenu), 'description' => 'Bon de livraison scanné'],
            [...($entetes ?? $this->mag), 'Accept' => 'application/json']);
    }

    public function test_joindre_lister_telecharger(): void
    {
        $f = $this->joindre('bl-ericsson.pdf', '%PDF-1.4 contenu du scan')->assertCreated()->json();
        $this->assertSame(['bl-ericsson.pdf', hash('sha256', '%PDF-1.4 contenu du scan')], [$f['nom'], $f['empreinte']]);
        $liste = $this->getJson("/v1/fichiers?entite=piece&entite_id={$this->bon['id']}", $this->mag)->assertOk()->json();
        $this->assertSame([$f['id']], array_column($liste, 'id'));

        $r = $this->get("/v1/fichiers/{$f['id']}/contenu", $this->mag)->assertOk();
        $this->assertSame('%PDF-1.4 contenu du scan', $r->streamedContent());

        $this->joindre('virus.exe', 'MZ')->assertStatus(400)->assertJsonPath('erreur.code', 'FICHIER_NON_AUTORISE');
        $this->joindre('a.pdf', 'x', null, 'n_importe_quoi')->assertStatus(400)->assertJsonPath('erreur.code', 'ENTITE_INCONNUE');
    }

    public function test_perimetre_et_retrait(): void
    {
        $f = $this->joindre('photo-casse.jpg', 'JPEGDATA')->assertCreated()->json();

        $ailleurs = $this->connecterAvec(['stock.consulter'], [$this->creerSite()]);
        $this->getJson("/v1/fichiers?entite=piece&entite_id={$this->bon['id']}", $ailleurs)->assertNotFound();
        $this->get("/v1/fichiers/{$f['id']}/contenu", [...$ailleurs, 'Accept' => 'application/json'])->assertNotFound();

        // Un collègue du même site voit, mais ne retire pas ce qu'il n'a pas ajouté
        $collegue = $this->connecterAvec(['stock.consulter'], [$this->site]);
        $this->postJson("/v1/fichiers/{$f['id']}/retirer", ['motif' => 'Mauvaise photo'], $collegue)
            ->assertForbidden()->assertJsonPath('erreur.code', 'RETRAIT_INTERDIT');
        $this->postJson("/v1/fichiers/{$f['id']}/retirer", ['motif' => 'Mauvaise photo'], $this->mag)->assertOk()->assertJsonPath('retire', true);

        $this->assertSame([], $this->getJson("/v1/fichiers?entite=piece&entite_id={$this->bon['id']}", $this->mag)->json());
        $this->assertCount(1, $this->getJson("/v1/fichiers?entite=piece&entite_id={$this->bon['id']}&avec_retires=1", $this->mag)->json());
        $this->get("/v1/fichiers/{$f['id']}/contenu", [...$this->mag, 'Accept' => 'application/json'])
            ->assertStatus(400)->assertJsonPath('erreur.code', 'FICHIER_RETIRE');

        try {
            DB::transaction(fn () => DB::table('socle.fichiers')->where('id', $f['id'])->delete());
            $this->fail('Une pièce jointe ne doit pas pouvoir être effacée.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_piece_jointe_sur_un_objet_commun_a_tous_les_sites(): void
    {
        $acheteur = $this->connecterAvec(['achats.consulter', 'achats.fournisseurs.gerer'], [$this->site]);
        $fournisseur = $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('ESF'), 'nom' => 'Fournisseur avec contrat'], $acheteur)->json();
        $this->joindre('contrat-cadre.pdf', '%PDF contrat', $acheteur, 'fournisseur', $fournisseur['id'])->assertCreated();
        $this->joindre('contrat-cadre.pdf', '%PDF contrat', $this->mag, 'fournisseur', $fournisseur['id'])->assertNotFound();   // sans droit Achats
    }
}
