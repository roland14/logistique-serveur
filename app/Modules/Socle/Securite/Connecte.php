<?php

namespace App\Modules\Socle\Securite;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Models\SessionConnexion;
use App\Modules\Socle\Models\Utilisateur;
use Illuminate\Http\Request;

/** L'utilisateur connecté pour la requête en cours, sa session et ses droits (calculés une seule fois). */
class Connecte
{
    private ?Droits $droits = null;

    public function __construct(
        public readonly Utilisateur $utilisateur,
        public readonly SessionConnexion $session,
    ) {}

    public static function depuis(Request $request): self
    {
        return $request->attributes->get('connecte') ?? throw ErreurMetier::nonAuthentifie();
    }

    public function id(): string
    {
        return $this->utilisateur->id;
    }

    public function droits(): Droits
    {
        return $this->droits ??= Droits::calculer($this->utilisateur->id);
    }
}
