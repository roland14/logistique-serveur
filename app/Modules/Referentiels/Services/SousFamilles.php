<?php

namespace App\Modules\Referentiels\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Règle de la logistique : chaque article est rangé dans une sous-famille.
 * Si l'on donne une famille seule, l'article va dans sa sous-famille « GÉNÉRAL » (créée au besoin), à reclasser plus tard.
 */
final class SousFamilles
{
    public const GENERAL = 'GÉNÉRAL';

    public function __construct(private readonly Catalogue $catalogue) {}

    /** Identifiant de sous-famille à utiliser pour un article (la même si c'en est déjà une). */
    public function pourArticle(Connecte $c, ?string $familleId): string
    {
        if ($familleId === null || $familleId === '') {
            throw ErreurMetier::regle('SOUS_FAMILLE_OBLIGATOIRE', 'Choisissez la famille et la sous-famille de l\'article.');
        }
        $f = DB::table('catalogue.familles')->where('id', $familleId)->first(['id', 'parent_id', 'nom'])
            ?? throw ErreurMetier::regle('FAMILLE_INCONNUE', 'Famille inconnue.');
        if ($f->parent_id !== null) {
            return $f->id;
        }
        $general = DB::table('catalogue.familles')->where('parent_id', $f->id)
            ->whereRaw("translate(lower(nom), 'é', 'e') = 'general'")->value('id');
        if ($general !== null) {
            return $general;
        }
        $nouvelle = $this->catalogue->creerFamille($c, ['code' => Codes::proposer('famille', 'General', $f->id), 'nom' => self::GENERAL,
            'parent_id' => $f->id]);
        DB::table('catalogue.familles')->where('id', $nouvelle->id)->update(['prefixe' => 'G']);

        return $nouvelle->id;
    }

    /** Pour les messages : « ENERGIE › GÉNÉRAL ». */
    public static function libelle(string $id): string
    {
        $f = DB::table('catalogue.familles as f')->leftJoin('catalogue.familles as p', 'p.id', '=', 'f.parent_id')
            ->where('f.id', $id)->first(['f.nom', 'p.nom as parent']);

        return $f ? Texte::nettoyer(($f->parent ? $f->parent.' › ' : '').$f->nom) : '';
    }
}
