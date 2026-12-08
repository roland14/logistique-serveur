<?php

namespace Tests\Feature\Documents;

use App\Commun\Dates;
use App\Modules\Socle\Models\Direction;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Documents PDF (bons, bons de commande, bordereaux, inventaires, demandes) et étiquettes à code-barres. */
class DocumentsTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    protected function setUp(): void
    {
        parent::setUp();
        $this->preparerStock();
    }

    private function pdf(string $url, ?array $entetes = null): TestResponse
    {
        $r = $this->get($url, [...($entetes ?? $this->mag), 'Accept' => 'application/json']);
        if ($r->getStatusCode() === 200) {
            $r->assertHeader('Content-Type', 'application/pdf');
            $this->assertStringStartsWith('%PDF-1.4', $r->getContent());
            $this->assertStringEndsWith("%%EOF\n", $r->getContent());
        }

        return $r;
    }

    /** Texte des pages du PDF (flux décompressés), pour vérifier ce qui est imprimé. */
    private static function texte(TestResponse $r): string
    {
        preg_match_all('/stream\n(.*?)\nendstream/s', $r->getContent(), $m);
        $texte = '';
        foreach ($m[1] as $flux) {
            $texte .= @gzuncompress($flux) ?: $flux;
        }

        return mb_convert_encoding($texte, 'UTF-8', 'Windows-1252');
    }

    private static function exemplaires(string $entite, string $id): array
    {
        return DB::table('socle.journal_audit')->where('entite', $entite)->where('entite_id', $id)->where('action', 'IMPRESSION')
            ->orderBy('id')->pluck('apres')->map(fn ($a) => json_decode($a, true)['exemplaire'])->all();
    }

    public function test_bon_d_entree_original_duplicata_et_annule(): void
    {
        $a = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $n = 'SN'.$this->code('');
        $bon = $this->entree([['article_id' => $a->id, 'quantite' => 2, 'series' => ["{$n}1", "{$n}2"]]],
            ['fournisseur' => 'Huawei Technologies Congo', 'numero_bl' => 'BL-2026-1187'])->assertCreated()->json();

        $original = $this->pdf("/v1/documents/bons/{$bon['id']}")->assertOk();
        $this->assertStringContainsString('inline; filename="'.$bon['numero'].'.pdf"', $original->headers->get('Content-Disposition'));
        $texte = self::texte($original);
        foreach (["Bon d'entrée", $bon['numero'], 'Huawei Technologies Congo', 'BL-2026-1187', $a->reference, "{$n}1", 'Magasinier'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertStringNotContainsString('(DUPLICATA)', $texte);

        $duplicata = $this->pdf("/v1/documents/bons/{$bon['id']}?telecharger=1")->assertOk();
        $this->assertStringStartsWith('attachment;', $duplicata->headers->get('Content-Disposition'));
        $this->assertStringContainsString('(DUPLICATA)', self::texte($duplicata));
        $this->assertSame(['ORIGINAL', 'DUPLICATA'], self::exemplaires('piece', $bon['id']));

        // Annulé : le filigrane le dit
        $this->postJson("/v1/stock/bons/{$bon['id']}/annuler", ['motif' => 'Erreur de saisie'], $this->mag)->assertOk();
        $this->assertStringContainsString('(ANNULÉ)', self::texte($this->pdf("/v1/documents/bons/{$bon['id']}")->assertOk()));

        // Un autre site ne l'imprime pas ; un identifiant invalide ne mène nulle part
        $ailleurs = $this->connecterAvec(['stock.consulter'], [$this->creerSite()]);
        $this->pdf("/v1/documents/bons/{$bon['id']}", $ailleurs)->assertNotFound();
        $this->pdf('/v1/documents/bons/pas-un-uuid')->assertNotFound();
    }

    public function test_bon_de_commande_projet_puis_valide_avec_montant_en_lettres(): void
    {
        $droits = ['achats.consulter', 'achats.commandes.saisir', 'achats.commandes.valider', 'achats.fournisseurs.gerer', 'stock.consulter'];
        $redacteur = $this->connecterAvec($droits, [$this->site]);
        $valideur = $this->connecterAvec($droits, [$this->site]);
        $four = $this->postJson('/v1/achats/fournisseurs', ['code' => $this->code('esf'), 'nom' => 'Ericsson Congo', 'nif' => 'M2006110000123'],
            $valideur)->assertCreated()->json();
        $a = $this->article();
        $cmd = $this->postJson('/v1/achats/commandes', ['site_id' => $this->site->id, 'fournisseur_id' => $four['id'],
            'objet' => 'Réapprovisionnement ONT', 'lignes' => [['article_id' => $a->id, 'quantite' => 10, 'prix_unitaire' => 45000]]],
            $redacteur)->assertCreated()->json();

        $projet = self::texte($this->pdf("/v1/documents/commandes/{$cmd['id']}", $redacteur)->assertOk());
        $this->assertStringContainsString('(PROJET)', $projet);

        $this->postJson("/v1/achats/commandes/{$cmd['id']}/valider", [], $valideur)->assertOk();
        $texte = self::texte($this->pdf("/v1/documents/commandes/{$cmd['id']}", $redacteur)->assertOk());
        foreach (['Bon de commande', $cmd['numero'], 'Ericsson Congo', 'NIF : M2006110000123', 'Quatre cent cinquante mille francs CFA'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertStringNotContainsString('(PROJET)', $texte);
        $this->assertStringNotContainsString('(DUPLICATA)', $texte);     // le projet imprimé ne compte pas comme original
        $this->assertSame(['PROJET', 'ORIGINAL'], self::exemplaires('commande', $cmd['id']));

        $this->pdf("/v1/documents/commandes/{$cmd['id']}", $this->connecterAvec(['achats.consulter'], [$this->creerSite()]))->assertNotFound();
    }

    public function test_feuille_d_inventaire_a_l_aveugle_et_etat_des_ecarts(): void
    {
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 7]])->assertCreated();
        $inv = $this->postJson('/v1/stock/inventaires', ['site_id' => $this->site->id, 'type_inventaire' => 'COMPLET'], $this->mag)
            ->assertCreated()->json();
        $compteur = $this->connecterAvec(['stock.inventaire.compter'], [$this->site]);

        $feuille = self::texte($this->pdf("/v1/documents/inventaires/{$inv['id']}", $compteur)->assertOk());
        $this->assertStringContainsString("Feuille d'inventaire", $feuille);
        $this->assertStringContainsString($a->reference, $feuille);
        $this->assertStringNotContainsString('Attendu', $feuille);         // à l'aveugle : pas de quantité attendue
        $this->pdf("/v1/documents/inventaires/{$inv['id']}?ecarts=1", $compteur)->assertForbidden()
            ->assertJsonPath('erreur.code', 'ECARTS_NON_VISIBLES');

        $ecarts = self::texte($this->pdf("/v1/documents/inventaires/{$inv['id']}?ecarts=1")->assertOk());
        $this->assertStringContainsString('Attendu', $ecarts);
        $this->assertStringContainsString('non compté', $ecarts);
    }

    public function test_bordereau_de_livraison_et_demande(): void
    {
        $transport = $this->connecterAvec(['transport.consulter', 'transport.gerer', 'stock.consulter'], [$this->site]);
        $lecteur = $this->connecterAvec(['transport.consulter'], [$this->site]);
        $a = $this->article();
        $this->entree([['article_id' => $a->id, 'quantite' => 10]])->assertCreated();
        $bs = $this->sortie([['article_id' => $a->id, 'quantite' => 3]], ['beneficiaire' => 'Chantier Mfilou'])->assertCreated()->json();
        $e = $this->postJson('/v1/transport/expeditions', ['site_id' => $this->site->id, 'type_destination' => 'CHANTIER',
            'destination' => 'Chantier fibre Mfilou', 'contact' => 'Chef de chantier', 'piece_ids' => [$bs['id']],
            'date_prevue' => Dates::aujourdhui()->addDay()->toDateString()], $transport)->assertCreated()->json();

        // Le transport imprime le bordereau, contenu des bons compris, même sans les droits du stock
        $texte = self::texte($this->pdf("/v1/documents/expeditions/{$e['id']}", $lecteur)->assertOk());
        foreach (['Bordereau de livraison', $e['numero'], 'Chantier fibre Mfilou', $bs['numero'], $a->reference, 'Destinataire'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
        $this->assertSame(['ORIGINAL'], self::exemplaires('expedition', $e['id']));

        $demandeur = $this->connecterAvec(['demandes.consulter', 'demandes.saisir', 'stock.consulter'], [$this->site]);
        $direction = Direction::create(['code' => $this->code('ESD'), 'nom' => 'Direction technique'])->refresh();
        $d = $this->postJson('/v1/demandes', ['site_id' => $this->site->id, 'direction_id' => $direction->id, 'demandeur' => 'M. Okemba',
            'service' => 'Exploitation réseau', 'objet' => 'Réparation fibre Mfilou', 'lignes' => [['article_id' => $a->id, 'quantite' => 4]]],
            $demandeur)->assertCreated()->json();
        $texte = self::texte($this->pdf("/v1/documents/demandes/{$d['id']}", $demandeur)->assertOk());
        foreach (['Demande de matériel', $d['numero'], 'M. Okemba', 'Direction technique'] as $attendu) {
            $this->assertStringContainsString($attendu, $texte);
        }
    }

    public function test_etiquettes(): void
    {
        $a = $this->article();
        $b = $this->article();
        $r = $this->pdf("/v1/documents/etiquettes/articles?article_ids[]={$a->id}&article_ids[]={$b->id}&copies=2&decalage=5")->assertOk();
        $texte = self::texte($r);
        // Deux exemplaires de chaque, la référence sous le code-barres
        $this->assertSame(2, substr_count($texte, "({$a->reference}) Tj"));
        $this->assertSame(2, substr_count($texte, "({$b->reference}) Tj"));

        $this->pdf('/v1/documents/etiquettes/articles')->assertStatus(422);
        $this->pdf('/v1/documents/etiquettes/articles?article_ids[]=00000000-0000-0000-0000-000000000000')->assertNotFound();
        $this->pdf("/v1/documents/etiquettes/articles?article_ids[]={$a->id}&copies=100&article_ids[]={$b->id}")->assertOk();

        $rayon = $this->emplacement('ESR');
        $texte = self::texte($this->pdf("/v1/documents/etiquettes/emplacements?site_id={$this->site->id}&emplacement_ids[]={$rayon['id']}")
            ->assertOk());
        $this->assertStringContainsString("({$this->site->code}/{$rayon['code']})", $texte);
        $this->pdf("/v1/documents/etiquettes/emplacements?site_id={$this->site->id}",
            $this->connecterAvec(['stock.consulter'], [$this->creerSite()]))->assertNotFound();

        // Une étiquette par numéro de série reçu
        $s = $this->article('U', ['mode_suivi' => 'SERIE', 'type_article' => 'EQUIPEMENT']);
        $n = 'SN'.$this->code('');
        $bon = $this->entree([['article_id' => $s->id, 'quantite' => 3, 'series' => ["{$n}1", "{$n}2", "{$n}3"]]])->assertCreated()->json();
        $texte = self::texte($this->pdf("/v1/documents/etiquettes/bons/{$bon['id']}")->assertOk());
        $this->assertSame(3, substr_count($texte, "(N° de série : {$n}"));
    }
}
