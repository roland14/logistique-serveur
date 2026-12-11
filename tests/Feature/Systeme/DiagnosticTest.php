<?php

namespace Tests\Feature\Systeme;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/** php artisan systeme:diagnostic : toutes les vérifications tournent et la base de test est complète. */
class DiagnosticTest extends TestCase
{
    use DatabaseTransactions;

    public function test_diagnostic_complet(): void
    {
        Artisan::call('systeme:diagnostic', ['--json' => true]);
        $r = json_decode(Artisan::output(), true);
        $this->assertIsArray($r, 'La sortie --json doit être du JSON.');
        $parLibelle = array_column($r['verifications'], 'niveau', 'libelle');

        foreach (['Connexion', 'Migrations', 'Schémas des modules', 'Protections (déclencheurs)', 'Stock = somme des mouvements',
                  'Numérotation sans trou'] as $essentiel) {
            $this->assertArrayHasKey($essentiel, $parLibelle);
            $this->assertSame('OK', $parLibelle[$essentiel], "{$essentiel} : ".json_encode(collect($r['verifications'])
                ->firstWhere('libelle', $essentiel)['detail'] ?? '', JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(count(array_filter($r['verifications'], fn ($v) => $v['niveau'] === 'ERREUR')), $r['erreurs']);
    }
}
