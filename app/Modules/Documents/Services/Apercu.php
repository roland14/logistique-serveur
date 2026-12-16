<?php

namespace App\Modules\Documents\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Pdf\Feuille;
use App\Commun\Pdf\Format;

/**
 * Aperçu d'un modèle de document avec les réglages enregistrés et des données d'exemple : pour voir le rendu du logo,
 * des couleurs, des pieds de page, du code QR et des signatures sans imprimer un vrai bon (rien n'est tracé au journal).
 */
class Apercu
{
    public function __construct(private readonly ReglagesDocuments $reglages) {}

    /** @return array{nom: string, contenu: string} */
    public function modele(string $modele, string $nomUtilisateur): array
    {
        if (! isset(ReglagesDocuments::MODELES[$modele])) {
            throw ErreurMetier::introuvable('Modèle de document inconnu.');
        }
        [$libelle, $titre, $signatures] = ReglagesDocuments::MODELES[$modele];
        $numero = match ($modele) {
            'bon_commande' => 'BC-BZV-26-00042',
            'bordereau' => 'EXP-BZV-26-00017',
            'inventaire' => 'INV-BZV-26-00003',
            'demande' => 'DEM-BZV-26-00128',
            'retour' => 'RF-BZV-26-00002',
            'consultation' => 'CF-BZV-26-00005',
            default => 'BS-BZV-MAG-26-00451',
        };
        $f = new Feuille($this->reglages->entete($modele, '/'), $this->reglages->titre($modele, $titre ?? $libelle), $numero, 'P',
            'APERÇU', Format::dateHeure(), $nomUtilisateur);
        $f->infos(['Site' => 'BZV-MAG — Magasin de Brazzaville', 'Date' => Format::date(now()->toDateString()),
            'Nature' => 'Exemple de document', 'Statut' => 'Validé']);
        $f->tableau([
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 12, 'align' => 'C'],
            ['titre' => 'Quantité', 'largeur' => 18, 'align' => 'D'],
        ], [
            ['1', 'CAB-FO-12', 'Câble fibre optique 12 brins', 'M', '500'],
            ['2', 'ONT-HG8245', 'Terminal optique (ONT)', 'U', '24'],
            ['3', 'CONN-SC-APC', 'Connecteur SC/APC', 'U', '200'],
        ]);
        if ($modele === 'bon_commande') {
            $f->paragraphe('Conditions', $this->reglages->texteBas($modele)
                ?? 'Le numéro de ce bon de commande doit figurer sur le bon de livraison et sur la facture. '
                .'Toute livraison non conforme à la commande pourra être refusée.', 7.5);
        } else {
            $f->paragraphe('Mentions', $this->reglages->texteBas($modele), 7.5);
        }
        $f->signatures($this->reglages->signatures($modele, array_map(fn ($s) => [$s, null], $signatures)));

        return ['nom' => "apercu-{$modele}.pdf", 'contenu' => $f->rendu()];
    }
}
