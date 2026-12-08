<?php

namespace App\Modules\Catalogue\Services;

/**
 * Un article est-il déjà utilisé (mouvements de stock, commandes…) ?
 * Les modules le déclarent dans config/modules.php (« utilisation_articles ») : classe avec une méthode statique
 * raison(string $articleId): ?string qui renvoie un texte (« il a des mouvements de stock ») ou null.
 */
class Utilisation
{
    /** @var array<int, callable(string): ?string> vérifications ajoutées à l'exécution (tests) */
    private static array $supplementaires = [];

    public static function ajouter(callable $verification): void
    {
        self::$supplementaires[] = $verification;
    }

    public static function vider(): void
    {
        self::$supplementaires = [];
    }

    public static function raison(string $articleId): ?string
    {
        foreach (config('modules.utilisation_articles', []) as $classe) {
            if ($raison = $classe::raison($articleId)) {
                return $raison;
            }
        }
        foreach (self::$supplementaires as $verification) {
            if ($raison = $verification($articleId)) {
                return $raison;
            }
        }

        return null;
    }
}
