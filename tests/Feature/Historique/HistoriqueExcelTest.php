<?php

namespace Tests\Feature\Historique;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Support\OutilsSocle;
use Tests\Support\OutilsStock;
use Tests\TestCase;

/** Historique repris du journal Excel : import (simulation, tout ou rien, remplacement), consultation, consommation des rapports. */
class HistoriqueExcelTest extends TestCase
{
    use DatabaseTransactions, OutilsSocle, OutilsStock;

    public function test_import_consultation_et_consommation(): void
    {
        $this->preparerStock();
        $gestion = $this->connecterAvec([...self::TOUS_DROITS_STOCK, 'stock.inventaire.valider'], [$this->site]);
        $a = $this->article();
        $site = $this->site->code;
        $il_y_a = fn (int $jours) => now()->subDays($jours)->format('d/m/Y');
        $fichier = "date;site;reference;sens;quantite;emploi;demandeur;document\n"
            ."{$il_y_a(60)};{$site};{$a->reference};S;90;R;DEW;BS094\n"          // consommation
            ."{$il_y_a(50)};{$site};{$a->reference};S;500;N;DEW;\n"              // nivellement : pas de la consommation
            ."{$il_y_a(40)};{$site};{$a->reference};E;200;E;;BL12\n";
        $importer = fn (string $contenu, bool $appliquer) => $this->post('/v1/imports/historique', [
            'fichier' => UploadedFile::fake()->createWithContent('historique.csv', $contenu), 'appliquer' => $appliquer ? '1' : '0',
        ], [...$gestion, 'Accept' => 'application/json']);

        // Simulation : rien d'écrit ; une ligne fausse : rien d'écrit non plus
        $r = $importer($fichier, false)->assertOk()->json();
        $this->assertSame([3, 1, false], [$r['creees'], $r['consommation'], $r['applique']]);
        $this->assertSame(0, DB::table('stock.historique_excel')->where('article_id', $a->id)->count());
        $faux = $importer($fichier."{$il_y_a(10)};{$site};INCONNU-XYZ;S;5;R;;\n", true)->assertOk()->json();
        $this->assertFalse($faux['applique']);
        $this->assertSame(5, $faux['erreurs'][0]['ligne']);
        $this->assertSame(0, DB::table('stock.historique_excel')->where('article_id', $a->id)->count());

        // Import réel ; le stock n'est pas touché
        $importer($fichier, true)->assertOk()->assertJsonPath('applique', true);
        $this->assertSame(3, DB::table('stock.historique_excel')->where('article_id', $a->id)->count());
        $this->assertEquals(0, $this->enStock($a));

        // Un nouvel import remplace l'historique du site
        $importer("date;site;reference;sens;quantite;emploi\n{$il_y_a(30)};{$site};{$a->reference};S;60;M\n", true)
            ->assertOk()->assertJsonPath('supprimees', 3)->assertJsonPath('creees', 1);
        $this->assertSame(1, DB::table('stock.historique_excel')->where('article_id', $a->id)->count());

        // Consultation sur la fiche article et résumé par site
        $lignes = $this->getJson("/v1/historique-excel/articles/{$a->id}", $gestion)->assertOk()->json();
        $this->assertSame([1, 'SORTIE', true], [$lignes['total'], $lignes['elements'][0]['sens'], $lignes['elements'][0]['consommation']]);
        $resume = collect($this->getJson('/v1/historique-excel/resume', $gestion)->assertOk()->json())->firstWhere('site_id', $this->site->id);
        $this->assertSame(1, $resume['lignes']);

        // Les rapports comptent cette consommation : 60 sur 6 mois = 10 par mois
        $s = $this->getJson('/v1/rapports/synthese', $gestion)->assertOk()->json();
        $this->assertEquals(10, collect($s['lignes'])->firstWhere('article_id', $a->id)['consommation_moyenne']);

        // Sans le droit d'import : refusé
        $lecteur = $this->connecterAvec(['stock.consulter'], [$this->site]);
        $this->post('/v1/imports/historique', ['fichier' => UploadedFile::fake()->createWithContent('h.csv', $fichier), 'appliquer' => '1'],
            [...$lecteur, 'Accept' => 'application/json'])->assertForbidden();
    }
}
