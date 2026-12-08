<?php

namespace App\Commun\Erreurs;

use RuntimeException;
use Throwable;

/**
 * Erreur prévue par les règles de gestion (stock insuffisant, droit manquant, doublon…).
 * Son message est écrit pour l'utilisateur : il est affiché tel quel par le frontend.
 */
class ErreurMetier extends RuntimeException
{
    public function __construct(
        public readonly string $codeErreur,
        string $message,
        public readonly int $statut = 400,
        ?Throwable $precedente = null,
        public readonly array $details = [],
    ) {
        parent::__construct($message, 0, $precedente);
    }

    public static function introuvable(string $message = 'Élément introuvable.'): self
    {
        return new self('NON_TROUVE', $message, 404);
    }

    public static function nonAuthentifie(string $message = 'Veuillez vous connecter.', string $code = 'NON_AUTHENTIFIE'): self
    {
        return new self($code, $message, 401);
    }

    public static function interdit(string $message = "Vous n'avez pas le droit d'effectuer cette action.",
                                    string $code = 'DROIT_INSUFFISANT', array $details = []): self
    {
        return new self($code, $message, 403, null, $details);
    }

    public static function conflit(string $message, string $code = 'CONFLIT', array $details = []): self
    {
        return new self($code, $message, 409, null, $details);
    }

    public static function regle(string $code, string $message, array $details = []): self
    {
        return new self($code, $message, 400, null, $details);
    }
}
