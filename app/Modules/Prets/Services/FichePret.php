<?php

namespace App\Modules\Prets\Services;

use App\Commun\Pdf\Feuille;
use App\Commun\Pdf\Format;
use App\Modules\Documents\Services\ReglagesDocuments;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Fiche de prêt (ou de décharge pour une affectation) : ce que l'agent emporte, signée à la remise et au retour.
 * Elle reprend la personnalisation des documents (logo, en-tête, pieds de page, code QR vers la page du prêt).
 */
class FichePret
{
    public function __construct(private readonly Prets $prets, private readonly ReglagesDocuments $reglages) {}

    /** @return array{nom: string, contenu: string} */
    public function rendre(Connecte $c, string $pretId): array
    {
        $p = $this->prets->detail($c, $pretId);
        $affectation = $p['type_pret'] === 'AFFECTATION';
        $titre = $this->reglages->titre('pret', $affectation ? 'Fiche de décharge de matériel' : 'Fiche de prêt de matériel');
        $f = new Feuille($this->reglages->entete('pret', "/prets/{$p['id']}"), $titre, $p['numero'], 'P',
            $p['statut'] === 'ANNULE' ? 'ANNULÉ' : null, Format::dateHeure(),
            (string) DB::table('socle.utilisateurs')->where('id', $c->id())->value('nom_complet'));

        $f->infos([
            'Agent' => $p['agent_nom'] ?? $p['agent'],
            'Matricule' => $p['matricule'],
            'Fonction' => $p['fonction'],
            'Téléphone' => $p['telephone'],
            'Site' => "{$p['site_code']} — {$p['site_nom']}",
            'Date du prêt' => Format::date($p['date_pret']),
            'Retour prévu' => $affectation ? 'Affectation durable' : Format::date($p['retour_prevu']),
            'Motif' => $p['motif'],
            'Lieu d\'intervention' => $p['lieu'],
            'Projet' => $p['projet'],
            'Bon de sortie' => $p['bon_sortie'],
            'Statut' => $p['libelle_statut'],
        ]);
        $avecCompteur = array_filter($p['lignes'], fn ($l) => $l['compteur_depart'] !== null) !== [];
        $colonnes = [
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'N° de série / lot', 'largeur' => 34],
            ['titre' => 'Qté', 'largeur' => 14, 'align' => 'D'],
        ];
        if ($avecCompteur) {
            $colonnes[] = ['titre' => 'Compteur', 'largeur' => 18, 'align' => 'D'];
        }
        $colonnes[] = ['titre' => 'État au retour', 'largeur' => 26];
        $lignes = array_map(function ($l) use ($avecCompteur) {
            $ligne = [(string) $l['ligne'], $l['reference'], $l['designation'], $l['serie'] ?? ($l['lot'] ? "Lot {$l['lot']}" : ''),
                Format::quantite($l['quantite']).' '.$l['unite']];
            if ($avecCompteur) {
                $ligne[] = $l['compteur_depart'] !== null ? Format::quantite($l['compteur_depart']) : '';
            }
            $ligne[] = $l['libelle_etat'] ?? '';

            return $ligne;
        }, $p['lignes']);
        $f->tableau($colonnes, $lignes);

        foreach ($p['retours'] as $r) {
            $rattache = implode(' · ', array_filter([$r['rendu_par_direction'] ?? null, $r['rendu_par_service'] ?? null]));
            $qui = 'Rapporté par '.($r['rendu_par'] ?? $p['agent']).(($r['par_emprunteur'] ?? true) || $rattache === '' ? '' : " — {$rattache}").($r['par_emprunteur'] ?? true ? '' : ' (pour '.($p['agent_nom'] ?? $p['agent']).')')
                .($r['recu_par'] ? ", reçu par {$r['recu_par']}" : '').'. ';
            $f->paragraphe('Retour du '.Format::date($r['date_retour']).($r['bon_entree'] ? " — bon {$r['bon_entree']}" : ''), $qui.
                implode(' ; ', array_map(fn ($x) => ($x['serie'] ? "{$x['reference']} n° {$x['serie']}" : "{$x['reference']} × ".Format::quantite($x['quantite']))
                    .' : '.mb_strtolower($x['libelle_etat']).($x['remarque'] ? " ({$x['remarque']})" : ''), $r['lignes'])).'.', 7.5);
        }
        $f->paragraphe('Engagement', $this->reglages->texteBas('pret') ?? ($affectation
            ? 'Je reconnais avoir reçu le matériel ci-dessus pour l\'exercice de mes fonctions. Je m\'engage à en prendre soin, à signaler '
              .'sans délai toute panne, perte ou vol, et à le restituer à la logistique à la demande ou à mon départ.'
            : 'Je reconnais avoir reçu le matériel ci-dessus en bon état de fonctionnement. Je m\'engage à l\'utiliser pour le motif indiqué, '
              .'à en prendre soin, à signaler sans délai toute panne, perte ou vol, et à le rendre à la logistique au plus tard à la date prévue.'), 7.5);
        $f->signatures($this->reglages->signatures('pret', [
            ['Remis par (magasin)', $p['cree_par']],
            [$affectation ? 'Reçu par (agent)' : 'Emprunteur', $p['agent_nom'] ?? $p['agent']],
            ['Retour constaté par', null],
        ]));

        return ['nom' => "{$p['numero']}.pdf", 'contenu' => $f->rendu()];
    }
}
