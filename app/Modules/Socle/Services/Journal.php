<?php

namespace App\Modules\Socle\Services;

use App\Modules\Socle\Models\JournalAudit;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Journal d'audit : chaque action sensible laisse une trace (qui, quand, quoi, avant/après).
 *
 * Après chaque écriture, les modules déclarés dans config/modules.php (« apres_journal ») sont prévenus
 * (les notifications, par exemple). Ils travaillent dans la même transaction que l'opération, mais à part
 * (point de sauvegarde) : s'ils échouent, l'erreur est consignée et l'opération continue normalement.
 */
class Journal
{
    public function ecrire(?string $acteurId, string $action, string $entite, mixed $entiteId = null,
                           ?array $avant = null, ?array $apres = null): void
    {
        $entree = JournalAudit::create([
            'utilisateur_id' => $acteurId,
            'action' => $action,
            'entite' => $entite,
            'entite_id' => $entiteId !== null ? (string) $entiteId : null,
            'avant' => $avant,
            'apres' => $apres,
            'adresse_ip' => request()?->ip(),
            'requete_id' => Context::get('requete_id'),
        ]);

        foreach (config('modules.apres_journal', []) as $classe) {
            try {
                DB::transaction(fn () => app($classe)->apresJournal($entree));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
