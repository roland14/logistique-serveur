<?php

namespace Tests\Feature\Referentiels;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Localités, types de site, préfixes de familles et références automatiques, emplois, import du fichier Excel du magasin. */
class ReferentielsDynamiquesTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    private array $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
        $this->admin = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'referentiels.sites.gerer', 'catalogue.referentiels.gerer',
            'catalogue.articles.gerer'], [$this->site]);
    }

    public function test_localites_et_types_de_site(): void
    {
        $nom = 'Localité '.$this->code('L');
        $loc = $this->postJson('/v1/localites', ['nom' => $nom, 'region' => 'Sangha'], $this->admin)->assertCreated()->json();
        $this->assertNotEmpty($loc['code']);                                     // code proposé à partir du nom
        $type = $this->postJson('/v1/types-site', ['libelle' => 'Zone '.$this->code('Z')], $this->admin)->assertCreated()->json();

        // Un site rattaché à la localité, d'un type créé à l'écran, avec un code proposé automatiquement
        $site = $this->postJson('/v1/sites', ['nom' => 'Magasin '.$nom, 'type_site' => $type['code'], 'localite_id' => $loc['id']], $this->admin)
            ->assertCreated()->json();
        $this->assertSame($loc['id'], $site['localite_id']);
        $this->assertSame($nom, $site['localite']);
        $this->assertSame($type['code'], $site['type_site']);
        $this->postJson('/v1/sites', ['nom' => 'Mauvais type', 'type_site' => 'N_EXISTE_PAS'], $this->admin)->assertStatus(422);

        // Renommer la localité met à jour ses sites ; le compte de sites est juste
        $this->patchJson("/v1/localites/{$loc['id']}", ['nom' => $nom.' Centre'], $this->admin)->assertOk()->assertJsonPath('nb_sites', 1);
        $this->assertSame($nom.' Centre', DB::table('socle.sites')->where('id', $site['id'])->value('localite'));

        // Droits : il faut gérer les sites
        $this->postJson('/v1/localites', ['nom' => 'Refusée'], $this->connecterAvec(['stock.consulter'], [$this->site]))->assertForbidden();
    }

    public function test_reference_automatique_famille_plus_sous_famille(): void
    {
        $famille = $this->postJson('/v1/catalogue/familles', ['nom' => 'Qualif '.$this->code('F'), 'prefixe' => 'Q'], $this->admin)
            ->assertCreated()->json();
        $sous = $this->postJson('/v1/catalogue/familles', ['nom' => 'Zone '.$this->code('S'), 'parent_id' => $famille['id']], $this->admin)
            ->assertCreated()->json();
        $this->assertNotEmpty($famille['code']);
        $this->assertSame('Z', $sous['prefixe']);                                // 1re lettre du nom par défaut
        $this->assertSame('QZ', $sous['prefixe_reference']);

        $prevue = $this->getJson("/v1/catalogue/articles/prochaine-reference?famille_id={$sous['id']}", $this->admin)
            ->assertOk()->assertJsonPath('prefixe', 'QZ')->json('reference');
        $uniteId = DB::table('catalogue.unites')->where('code', 'U')->value('id');
        $fournisseur = $this->fournisseurEssai();
        $a1 = $this->postJson('/v1/catalogue/articles', ['designation' => 'Article auto 1', 'unite_id' => $uniteId, 'famille_id' => $sous['id'], 'fournisseur_id' => $fournisseur], $this->admin)
            ->assertCreated()->json();
        $this->assertSame($prevue, $a1['reference']);
        $a2 = $this->postJson('/v1/catalogue/articles', ['designation' => 'Article auto 2', 'unite_id' => $uniteId, 'famille_id' => $sous['id'], 'fournisseur_id' => $fournisseur], $this->admin)
            ->assertCreated()->json();
        $this->assertSame('QZ'.str_pad((string) ((int) substr($prevue, 2) + 1), 3, '0', STR_PAD_LEFT), $a2['reference']);

        // Sous-famille obligatoire ; une famille seule va dans sa sous-famille GÉNÉRAL (référence QG…)
        $this->postJson('/v1/catalogue/articles', ['designation' => 'Sans famille', 'unite_id' => $uniteId, 'fournisseur_id' => $fournisseur], $this->admin)->assertStatus(422);
        $general = $this->postJson('/v1/catalogue/articles', ['designation' => 'Famille seule', 'unite_id' => $uniteId, 'famille_id' => $famille['id'], 'fournisseur_id' => $fournisseur], $this->admin)
            ->assertCreated()->json();
        $this->assertSame('GÉNÉRAL', $general['famille']['nom']);
        $this->assertStringStartsWith('QG', $general['reference']);

        // Une référence saisie à la main reste possible
        $manuelle = $this->code('MAN');
        $this->postJson('/v1/catalogue/articles', ['reference' => $manuelle, 'designation' => 'Manuel', 'unite_id' => $uniteId, 'famille_id' => $sous['id'], 'fournisseur_id' => $fournisseur], $this->admin)
            ->assertCreated()->assertJsonPath('reference', $manuelle);

        // Codes courts : lettre(s) + numéro, comme les références (famille Q.., sous-famille QZ..)
        $this->assertMatchesRegularExpression('/^Q\d{2,}$/', $famille['code']);
        $this->assertMatchesRegularExpression('/^QZ\d{2,}$/', $sous['code']);
        $suivant = $this->getJson('/v1/codes/proposition?type=famille&nom='.urlencode($famille['nom']), $this->admin)->assertOk()->json('code');
        $this->assertSame((int) substr($famille['code'], 1) + 1, (int) substr($suivant, 1));
        $this->getJson('/v1/codes/proposition?type=site&nom='.urlencode('Magasin de Brazzaville'), $this->admin)
            ->assertOk()->assertJsonPath('code', fn ($c) => str_starts_with($c, 'MB'));

        // Le code d'une famille peut être corrigé ; un code déjà pris est refusé
        $nouveau = $this->code('FAM');
        $this->patchJson("/v1/catalogue/familles/{$famille['id']}", ['code' => $nouveau], $this->admin)->assertOk()->assertJsonPath('code', $nouveau);
        $this->patchJson("/v1/catalogue/familles/{$sous['id']}", ['code' => $nouveau], $this->admin)->assertStatus(409);
    }

    public function test_emploi_sur_un_bon_de_sortie(): void
    {
        $emplois = $this->getJson('/v1/stock/emplois?actifs_seulement=1', $this->admin)->assertOk()->json();
        $this->assertContains('Raccordement', array_column($emplois, 'libelle'));
        $emploi = $this->postJson('/v1/stock/emplois', ['libelle' => 'Essai '.$this->code('E')], $this->admin)->assertCreated()->json();

        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 5]], [], $this->admin)->assertCreated();
        $bon = $this->sortie([['article_id' => $a->id, 'quantite' => 2]], ['emploi_id' => $emploi['id']], $this->admin)->assertCreated()->json();
        $this->getJson("/v1/stock/bons/{$bon['id']}", $this->admin)->assertOk()
            ->assertJsonPath('emploi_id', $emploi['id'])->assertJsonPath('emploi', $emploi['libelle']);
        $this->sortie([['article_id' => $a->id, 'quantite' => 1]], ['emploi_id' => '00000000-0000-0000-0000-000000000000'], $this->admin)
            ->assertStatus(422);
    }

    public function test_import_au_format_du_fichier_excel_du_magasin(): void
    {
        $f = 'Famille '.$this->code('X');
        $sf = 'Sous '.$this->code('Y');
        $csv = "Famille;Sous famille;Article;Ref;U\n{$f};{$sf};Point d'accès essai;;Pcs\n{$f};{$sf};Second article;;\n";
        $r = $this->post('/v1/imports/articles', ['fichier' => UploadedFile::fake()->createWithContent('base.csv', $csv), 'appliquer' => '1'],
            [...$this->admin, 'Accept' => 'application/json'])->assertOk()->json();
        $this->assertTrue($r['applique'], json_encode($r['erreurs']));
        $this->assertSame(2, $r['creees']);
        $messages = implode(' | ', array_column($r['avertissements'], 'message'));
        $this->assertStringContainsString('Famille', $messages);
        $this->assertStringContainsString('Sous-famille', $messages);
        $this->assertStringContainsString('Unité vide', $messages);

        $sousId = DB::table('catalogue.familles')->where('nom', $sf)->value('id');
        $articles = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('a.famille_id', $sousId)->orderBy('a.reference')->get(['a.reference', 'u.code as unite']);
        $this->assertCount(2, $articles);
        $this->assertSame(['U', 'U'], $articles->pluck('unite')->all());                // « Pcs » = U
        $prefixe = strtoupper(substr($f, 0, 1)).strtoupper(substr($sf, 0, 1));
        $this->assertMatchesRegularExpression('/^'.$prefixe.'\d{3,}$/', $articles[0]->reference);
    }

    /** Fournisseur d'essai : un article et un pneu doivent maintenant en avoir un. */
    private function fournisseurEssai(): string
    {
        return DB::table('achats.fournisseurs')->insertGetId(['code' => $this->code('FE'), 'nom' => 'Fournisseur essai'], 'id');
    }
}
