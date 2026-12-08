<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Piece;
use Illuminate\Support\Facades\DB;

/**
 * Bons d'ajustement (AJ) : casse, perte, vol, péremption, matériel trouvé, écart constaté, correction.
 * Quantité positive : entrée ; négative : sortie. Le motif est obligatoire. Les inventaires produiront aussi des AJ.
 */
class Ajustements
{
    public function __construct(private readonly Journal $journal) {}

    public function saisir(Connecte $c, array $d): Piece
    {
        $d['site_id'] = strtolower($d['site_id']);
        $c->droits()->exigerSite('stock.ajustement.saisir', $d['site_id']);
        $site = Emplacements::siteActif($d['site_id']);
        $jour = Mouvements::controlerDate($d['date_piece'] ?? null);
        [$libelle, $sensImpose] = Piece::NATURES_AJUSTEMENT[$d['nature']];

        $lignes = [];
        foreach ($d['lignes'] as $l) {
            [$sens, $absolu] = Quantites::signe($l['quantite']);
            $ligne = Mouvements::preparer($l, $site, entree: $sens > 0, quantite: $absolu);
            if ($sensImpose !== 0 && $sens !== $sensImpose) {
                throw ErreurMetier::regle('SIGNE_INCOHERENT', "{$ligne['article']->reference} : un ajustement « {$libelle} » "
                    .($sensImpose < 0 ? 'retire du stock : saisissez une quantité négative.' : 'ajoute du stock : saisissez une quantité positive.'));
            }
            $lignes[] = [$sens, $ligne];
        }

        return DB::transaction(function () use ($c, $d, $site, $jour, $lignes) {
            $p = Mouvements::nouvellePiece($c, 'AJ', $site, $jour, [
                'nature' => $d['nature'],
                'motif' => Texte::nettoyer($d['motif']),
                'reference_externe' => Texte::nettoyer($d['reference_externe'] ?? null),
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $n = 0;
            foreach ($lignes as [$sens, $ligne]) {
                if ($sens > 0) {
                    Mouvements::entrer($p, $n, $ligne, $site);
                } else {
                    // Retrait : emplacement indiqué (quarantaine comprise : on peut constater la casse d'un matériel bloqué)
                    // ou prélèvement automatique hors quarantaine. Un appareil cassé passe « mis au rebut », un appareil
                    // perdu ou volé passe « perdu ».
                    Mouvements::sortir($p, $n, $ligne, $site, $d['nature'], quarantaineAutorisee: true);
                }
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'piece', $p->id,
                apres: ['numero' => $p->numero, 'nature' => $p->nature, 'motif' => $p->motif, 'nb_lignes' => $n]);

            return $p;
        });
    }
}
