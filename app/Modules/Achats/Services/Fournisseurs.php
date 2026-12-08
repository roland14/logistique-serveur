<?php

namespace App\Modules\Achats\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Achats\Models\Fournisseur;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Fichier des fournisseurs, commun à tous les sites. Un fournisseur ne s'efface pas : il se désactive. */
class Fournisseurs
{
    private const CHAMPS = ['code', 'nom', 'nif', 'telephone', 'email', 'adresse', 'contact', 'delai_jours', 'actif'];

    public function __construct(private readonly Journal $journal) {}

    /** ?recherche=&actif=oui|non|tous */
    public function lister(array $f): Builder
    {
        $q = Fournisseur::query();
        match ($f['actif'] ?? 'oui') {
            'oui' => $q->where('actif', true),
            'non' => $q->where('actif', false),
            default => null,
        };
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('code', 'ilike', $motif)->orWhere('nom', 'ilike', $motif)->orWhere('nif', 'ilike', $motif));
        }

        return $q->orderBy('nom');
    }

    public function creer(Connecte $c, array $d): Fournisseur
    {
        $d = self::nettoyer($d);
        if (Fournisseur::where('code', $d['code'])->exists()) {
            throw ErreurMetier::conflit("Le code fournisseur {$d['code']} est déjà utilisé.", 'CODE_DEJA_UTILISE');
        }

        return DB::transaction(function () use ($c, $d) {
            $f = Fournisseur::create([...$d, 'actif' => true])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'fournisseur', $f->id, apres: $f->only(self::CHAMPS));

            return $f;
        });
    }

    public function modifier(Connecte $c, Fournisseur $f, array $d): Fournisseur
    {
        $d = self::nettoyer($d);
        $avant = $f->only(self::CHAMPS);

        return DB::transaction(function () use ($c, $f, $d, $avant) {
            $f->fill($d)->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'fournisseur', $f->id, $avant, $f->only(self::CHAMPS));

            return $f;
        });
    }

    private static function nettoyer(array $d): array
    {
        if (array_key_exists('code', $d)) {
            $d['code'] = Texte::code($d['code']);
        }
        foreach (['nom', 'nif', 'telephone', 'email', 'adresse', 'contact'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $d[$champ] = Texte::nettoyer($d[$champ]);
            }
        }
        if (isset($d['email'])) {
            $d['email'] = mb_strtolower($d['email']);
        }

        return $d;
    }
}
