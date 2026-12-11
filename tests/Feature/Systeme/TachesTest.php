<?php

namespace Tests\Feature\Systeme;

use Tests\TestCase;

/** Tâches planifiées par appel HTTP (Vercel Cron) : fermées sans le bon secret. */
class TachesTest extends TestCase
{
    public function test_taches_protegees_par_le_secret(): void
    {
        config(['socle.secret_taches' => null]);
        $this->getJson('/v1/systeme/taches/purger', ['Authorization' => 'Bearer x'])->assertUnauthorized();

        config(['socle.secret_taches' => 'secret-essai-123']);
        $this->getJson('/v1/systeme/taches/purger', ['Authorization' => 'Bearer mauvais'])->assertUnauthorized();
        $this->getJson('/v1/systeme/taches/inconnue', ['Authorization' => 'Bearer secret-essai-123'])->assertNotFound();
    }
}
