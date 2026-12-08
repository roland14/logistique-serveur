<?php

namespace App\Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * php artisan notifications:courriels : envoie par courriel les alertes et urgences pas encore envoyées
 * (si NOTIFICATIONS_COURRIEL=true). Lancée toutes les 5 minutes par le planificateur, hors de toute opération :
 * un serveur de courriel lent ou en panne ne ralentit jamais la saisie.
 */
class EnvoyerCourriels extends Command
{
    protected $signature = 'notifications:courriels {--limite=200}';

    protected $description = 'Envoie par courriel les alertes et urgences en attente';

    public function handle(): int
    {
        if (! config('notifications.courriel')) {
            $this->info('Envoi par courriel désactivé (NOTIFICATIONS_COURRIEL=false).');

            return self::SUCCESS;
        }
        $attente = DB::table('notifications.notifications as n')->join('socle.utilisateurs as u', 'u.id', '=', 'n.utilisateur_id')
            ->whereIn('n.niveau', ['ALERTE', 'URGENT'])->whereNull('n.courriel_le')->whereNull('n.lue_le')
            ->where('n.cree_le', '>', now()->subDays(2))->whereNotNull('u.email')->where('u.actif', true)
            ->orderBy('n.cree_le')->limit((int) $this->option('limite'))
            ->get(['n.id', 'n.niveau', 'n.titre', 'n.message', 'u.email', 'u.nom_complet']);
        $envoyes = $echecs = 0;
        foreach ($attente as $n) {
            try {
                $corps = "Bonjour {$n->nom_complet},\n\n{$n->titre}\n".($n->message ? "\n{$n->message}\n" : '')
                    ."\nOuvrez l'application de gestion logistique pour le détail.\n\nMessage automatique, merci de ne pas y répondre.";
                Mail::raw($corps, fn ($m) => $m->to($n->email)->subject(($n->niveau === 'URGENT' ? '[URGENT] ' : '').$n->titre));
                DB::table('notifications.notifications')->where('id', $n->id)->update(['courriel_le' => now()]);
                $envoyes++;
            } catch (Throwable $e) {
                $echecs++;
                report($e);
            }
        }
        $this->info("{$envoyes} courriel(s) envoyé(s)".($echecs ? ", {$echecs} échec(s) (nouvel essai au prochain passage)" : '').'.');

        return $echecs > 0 && $envoyes === 0 ? self::FAILURE : self::SUCCESS;
    }
}
