<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Emplacement;
use App\Modules\Stock\Models\Piece;
use Illuminate\Support\Facades\DB;

/**
 * Bons de déplacement interne (DP) : d'un emplacement à un autre sur le même site.
 *  - DEPLACEMENT : entre emplacements ordinaires (pas de quarantaine) ;
 *  - MISE_EN_QUARANTAINE : vers un emplacement de quarantaine (matériel douteux, en attente d'expertise) ;
 *  - LIBERATION_QUARANTAINE : de la quarantaine vers un emplacement ordinaire. Droit dédié et motif obligatoire.
 * Le stock total du site ne change pas ; seule sa répartition change.
 */
class Deplacements
{
    private const PERMISSIONS = [
        'DEPLACEMENT' => 'stock.deplacement.saisir',
        'MISE_EN_QUARANTAINE' => 'stock.deplacement.saisir',
        'LIBERATION_QUARANTAINE' => 'stock.quarantaine.liberer',
    ];

    public function __construct(private readonly Journal $journal) {}

    public function saisir(Connecte $c, array $d): Piece
    {
        $d['site_id'] = strtolower($d['site_id']);
        $nature = $d['nature'] ?? 'DEPLACEMENT';
        $c->droits()->exigerSite(self::PERMISSIONS[$nature], $d['site_id']);
        $site = Emplacements::siteActif($d['site_id']);
        $jour = Mouvements::controlerDate($d['date_piece'] ?? null);
        $motif = Texte::nettoyer($d['motif'] ?? null);
        if ($nature !== 'DEPLACEMENT' && ($motif === null || mb_strlen($motif) < 5)) {
            throw ErreurMetier::regle('MOTIF_OBLIGATOIRE', 'Indiquez le motif de la '.mb_strtolower(Piece::NATURES_DEPLACEMENT[$nature])
                .' (5 caractères au moins).');
        }

        $lignes = [];
        foreach ($d['lignes'] as $l) {
            $ligne = Mouvements::preparer($l, $site, entree: false, champEmplacement: 'emplacement_depart_id');
            $depart = $ligne['emplacement'];
            $arrivee = Emplacements::duSite($l['emplacement_arrivee_id'], $site->id);
            if ($depart->id === $arrivee->id) {
                throw ErreurMetier::regle('MEME_EMPLACEMENT', "{$ligne['article']->reference} : l'emplacement d'arrivée doit être différent du départ.");
            }
            self::controlerNature($nature, $depart, $arrivee);
            $lignes[] = [$ligne, $arrivee];
        }

        return DB::transaction(function () use ($c, $d, $site, $jour, $lignes, $nature, $motif) {
            $p = Mouvements::nouvellePiece($c, 'DP', $site, $jour, [
                'nature' => $nature,
                'motif' => $motif,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $n = 0;
            foreach ($lignes as [$ligne, $arrivee]) {
                // Sortie du départ (lot par lot, appareil par appareil), puis entrée à l'arrivée à l'identique.
                foreach (Mouvements::sortir($p, $n, $ligne, $site, 'DEPLACEMENT', quarantaineAutorisee: true) as [, $q, $lotId, $series]) {
                    Mouvements::passerEntree($p, $n, $ligne['article']->id, $arrivee->id, $q, $lotId, $series);
                }
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'piece', $p->id,
                apres: ['numero' => $p->numero, 'nature' => $nature, 'motif' => $motif, 'nb_lignes' => count($lignes)]);

            return $p;
        });
    }

    private static function controlerNature(string $nature, Emplacement $depart, Emplacement $arrivee): void
    {
        $deQ = $depart->type_emplacement === 'QUARANTAINE';
        $versQ = $arrivee->type_emplacement === 'QUARANTAINE';
        $ok = match ($nature) {
            'DEPLACEMENT' => ! $deQ && ! $versQ,
            'MISE_EN_QUARANTAINE' => ! $deQ && $versQ,
            'LIBERATION_QUARANTAINE' => $deQ && ! $versQ,
        };
        if (! $ok) {
            throw ErreurMetier::regle('NATURE_DEPLACEMENT', match ($nature) {
                'DEPLACEMENT' => "La quarantaine ne se touche pas par un simple déplacement : utilisez « mise en quarantaine » "
                    .'ou « libération de quarantaine ».',
                'MISE_EN_QUARANTAINE' => "Une mise en quarantaine va d'un emplacement ordinaire vers un emplacement de quarantaine.",
                'LIBERATION_QUARANTAINE' => "Une libération va d'un emplacement de quarantaine vers un emplacement ordinaire.",
            });
        }
    }
}
