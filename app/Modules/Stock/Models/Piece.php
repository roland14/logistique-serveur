<?php

namespace App\Modules\Stock\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Bon : BE entrée, BS sortie, AJ ajustement, DP déplacement interne, BT expédition et BR réception de transfert,
 * AN annulation d'un autre bon. Son numéro est attribué sans trou ; la base interdit de le modifier ou de l'effacer.
 */
class Piece extends Modele
{
    public const TYPES = [
        'BE' => "Bon d'entrée",
        'BS' => 'Bon de sortie',
        'AN' => "Bon d'annulation",
        'AJ' => "Bon d'ajustement",
        'DP' => 'Bon de déplacement interne',
        'BT' => 'Bon de transfert (expédition)',
        'BR' => 'Réception de transfert',
    ];

    /** Ajustements : [libellé, sens imposé] (1 entrée, -1 sortie, 0 l'un ou l'autre). */
    public const NATURES_AJUSTEMENT = [
        'CASSE' => ['Casse', -1],
        'PERTE' => ['Perte', -1],
        'VOL' => ['Vol', -1],
        'PEREMPTION' => ['Péremption', -1],
        'TROUVE_EN_STOCK' => ['Matériel trouvé en stock', 1],
        'ECART_CONSTATE' => ['Écart constaté', 0],
        'CORRECTION_SAISIE' => ['Correction de saisie', 0],
    ];

    public const NATURES_DEPLACEMENT = [
        'DEPLACEMENT' => "Déplacement d'emplacement",
        'MISE_EN_QUARANTAINE' => 'Mise en quarantaine',
        'LIBERATION_QUARANTAINE' => 'Libération de quarantaine',
    ];

    public const NATURES_ENTREE = [
        'RECEPTION_FOURNISSEUR' => 'Réception fournisseur',
        'RETOUR_CHANTIER' => 'Retour de chantier',
        'RECUPERATION' => 'Matériel récupéré (dépose)',
        'STOCK_INITIAL' => 'Stock initial',
        'AUTRE_ENTREE' => 'Autre entrée',
    ];

    public const NATURES_SORTIE = [
        'SORTIE_DEMANDE' => 'Sortie sur demande',
        'CONSOMMATION_INTERNE' => 'Consommation interne',
        'REBUT' => 'Mise au rebut',
        'RETOUR_FOURNISSEUR' => 'Retour au fournisseur',
        'AUTRE_SORTIE' => 'Autre sortie',
    ];

    /** Seules ces sorties peuvent prendre du matériel en quarantaine. */
    public const NATURES_DEPUIS_QUARANTAINE = ['REBUT', 'RETOUR_FOURNISSEUR'];

    protected $table = 'stock.pieces';

    protected $casts = ['date_piece' => 'date'];

    public static function libelleNature(string $nature): string
    {
        return [
            ...self::NATURES_ENTREE,
            ...self::NATURES_SORTIE,
            ...array_map(fn ($n) => $n[0], self::NATURES_AJUSTEMENT),
            ...self::NATURES_DEPLACEMENT,
            'INVENTAIRE' => "Ajustement d'inventaire",
            'TRANSFERT_SORTIE' => 'Transfert vers un autre site',
            'TRANSFERT_ENTREE' => "Réception d'un transfert",
            'ANNULATION' => 'Annulation',
            'PRET' => 'Prêt de matériel',
            'RETOUR_PRET' => 'Retour de prêt',
            'RETOUR_SORTIE' => 'Retour de matériel sorti',
        ][$nature] ?? $nature;
    }

    public function mouvements(): HasMany
    {
        return $this->hasMany(Mouvement::class, 'piece_id')->orderBy('ligne');
    }
}
