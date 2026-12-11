<?php

namespace App\Modules\Achats\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Liens article ↔ fournisseur : un article peut venir de plusieurs fournisseurs, dont un principal.
 *
 * Les liens vivent avec les documents :
 *  - un bon de commande validé crée les liens manquants (l'article est maintenant acheté chez ce fournisseur) ;
 *  - une réception met à jour le dernier prix et la date de dernière livraison ;
 *  - un article sans fournisseur principal prend le premier qui le livre.
 * La référence chez le fournisseur devient un code reconnu au scan et à la recherche.
 */
class ArticlesFournisseurs
{
    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ lecture

    public function duArticle(string $articleId): array
    {
        return self::requete()->where('af.article_id', $articleId)
            ->orderByDesc('af.principal')->orderByDesc('af.derniere_livraison')->orderBy('f.nom')
            ->get()->map(fn ($x) => self::sortie($x))->all();
    }

    /** Articles déjà achetés chez ce fournisseur (pour le bon de commande : proposés en premier, avec le dernier prix). */
    public function duFournisseur(string $fournisseurId, ?string $recherche): array
    {
        $q = self::requete()->where('af.fournisseur_id', $fournisseurId)->where('a.actif', true);
        if ($v = trim((string) $recherche)) {
            $motif = '%'.str_replace(['%', '_'], ['\%', '\_'], $v).'%';
            $q->where(fn ($w) => $w->where('a.reference', 'ilike', $motif)->orWhere('a.designation', 'ilike', $motif)
                ->orWhere('af.reference_fournisseur', 'ilike', $motif));
        }

        return $q->orderByDesc('af.derniere_livraison')->orderBy('a.reference')->limit(300)
            ->get()->map(fn ($x) => self::sortie($x))->all();
    }

    public static function sortie(object $x): array
    {
        return [
            'id' => $x->id, 'article_id' => $x->article_id, 'reference' => $x->reference, 'designation' => $x->designation,
            'unite' => $x->unite, 'mode_suivi' => $x->mode_suivi, 'fournisseur_id' => $x->fournisseur_id, 'fournisseur_code' => $x->fournisseur_code,
            'fournisseur' => $x->fournisseur, 'reference_fournisseur' => $x->reference_fournisseur,
            'dernier_prix' => $x->dernier_prix !== null ? (float) $x->dernier_prix : null, 'devise' => $x->devise,
            'derniere_livraison' => $x->derniere_livraison, 'delai_jours' => $x->delai_jours !== null ? (int) $x->delai_jours : null,
            'principal' => (bool) $x->principal,
        ];
    }

    // ------------------------------------------------------------------ saisie à l'écran

    /** Ajout ou mise à jour du lien (même article, même fournisseur : un seul lien). */
    public function enregistrer(Connecte $c, string $articleId, array $d): array
    {
        self::exigerGestion($c);
        DB::table('catalogue.articles')->where('id', $articleId)->exists() || throw ErreurMetier::introuvable('Article introuvable.');
        DB::table('achats.fournisseurs')->where('id', $d['fournisseur_id'])->exists() || throw ErreurMetier::introuvable('Fournisseur introuvable.');

        return DB::transaction(function () use ($c, $articleId, $d) {
            $id = self::lier($articleId, $d['fournisseur_id']);
            $avertissement = $this->appliquer($id, $d);
            $this->journal->ecrire($c->id(), 'LIEN_FOURNISSEUR', 'article', $articleId, apres: [...$d]);

            return [...$this->lire($id), 'avertissement' => $avertissement];
        });
    }

    public function modifier(Connecte $c, string $id, array $d): array
    {
        self::exigerGestion($c);
        $avant = DB::table('achats.articles_fournisseurs')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Lien introuvable.');

        return DB::transaction(function () use ($c, $id, $d, $avant) {
            $avertissement = $this->appliquer($id, $d);
            $this->journal->ecrire($c->id(), 'LIEN_FOURNISSEUR', 'article', $avant->article_id, avant: (array) $avant, apres: $d);

            return [...$this->lire($id), 'avertissement' => $avertissement];
        });
    }

    /** Retrait d'un lien ; si c'était le principal, le fournisseur de la dernière livraison le devient. */
    public function retirer(Connecte $c, string $id): void
    {
        self::exigerGestion($c);
        $lien = DB::table('achats.articles_fournisseurs')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Lien introuvable.');
        DB::transaction(function () use ($c, $lien) {
            DB::table('achats.articles_fournisseurs')->where('id', $lien->id)->delete();
            if ($lien->principal) {
                $suivant = DB::table('achats.articles_fournisseurs')->where('article_id', $lien->article_id)
                    ->orderByDesc('derniere_livraison')->value('id');
                $suivant ? self::definirPrincipal($suivant)
                    : DB::table('catalogue.articles')->where('id', $lien->article_id)->update(['fournisseur_id' => null]);
            }
            $this->journal->ecrire($c->id(), 'LIEN_FOURNISSEUR_RETIRE', 'article', $lien->article_id, avant: (array) $lien);
        });
    }

    // ------------------------------------------------------------------ à partir des documents

    /**
     * Crée le lien s'il n'existe pas. L'article sans fournisseur principal le prend comme principal.
     * Met à jour le dernier prix / la dernière livraison si on les donne.
     */
    public static function lier(string $articleId, string $fournisseurId, ?float $prix = null, ?string $devise = null, ?string $livraison = null): string
    {
        $id = DB::table('achats.articles_fournisseurs')->where('article_id', $articleId)->where('fournisseur_id', $fournisseurId)->value('id');
        if ($id === null) {
            $id = (string) Str::uuid();
            DB::table('achats.articles_fournisseurs')->insert(['id' => $id, 'article_id' => $articleId, 'fournisseur_id' => $fournisseurId]);
        }
        $maj = [];
        if ($prix !== null && $prix > 0) {
            $maj += ['dernier_prix' => $prix, 'devise' => $devise ?? 'XAF'];
        }
        if ($livraison !== null) {
            $maj['derniere_livraison'] = $livraison;
        }
        if ($maj !== []) {
            DB::table('achats.articles_fournisseurs')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
        }
        if (! DB::table('achats.articles_fournisseurs')->where('article_id', $articleId)->where('principal', true)->exists()) {
            self::definirPrincipal($id);
        }

        return $id;
    }

    /** Ce fournisseur devient le principal de l'article (lien créé s'il manquait). */
    public static function principal(string $articleId, string $fournisseurId): void
    {
        self::definirPrincipal(self::lier($articleId, $fournisseurId));
    }

    /** Bon de commande validé : ses articles sont maintenant achetés chez ce fournisseur. Rend le nombre de liens créés. */
    public static function lierCommande(string $commandeId): int
    {
        $commande = DB::table('achats.commandes')->where('id', $commandeId)->first(['fournisseur_id']);
        if (! $commande) {
            return 0;
        }
        $nouveaux = 0;
        foreach (DB::table('achats.lignes')->where('commande_id', $commandeId)->distinct()->pluck('article_id') as $articleId) {
            $existait = DB::table('achats.articles_fournisseurs')->where('article_id', $articleId)
                ->where('fournisseur_id', $commande->fournisseur_id)->exists();
            self::lier($articleId, $commande->fournisseur_id);
            $nouveaux += $existait ? 0 : 1;
        }

        return $nouveaux;
    }

    /** Articles d'un bon de commande jamais achetés chez son fournisseur (avertissement avant validation). */
    public static function nouveauxPourCommande(string $fournisseurId, array $articleIds): array
    {
        $connus = DB::table('achats.articles_fournisseurs')->where('fournisseur_id', $fournisseurId)
            ->whereIn('article_id', $articleIds)->pluck('article_id')->all();

        return array_values(array_diff(array_map('strtolower', $articleIds), $connus));
    }

    // ------------------------------------------------------------------ outils

    private function appliquer(string $id, array $d): ?string
    {
        $maj = [];
        foreach (['dernier_prix', 'delai_jours', 'devise'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $maj[$champ] = $d[$champ];
            }
        }
        $avertissement = null;
        if (array_key_exists('reference_fournisseur', $d)) {
            $maj['reference_fournisseur'] = Texte::nettoyer($d['reference_fournisseur']);
            $avertissement = self::codeFournisseur($id, $maj['reference_fournisseur']);
        }
        if ($maj !== []) {
            DB::table('achats.articles_fournisseurs')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
        }
        if ($d['principal'] ?? false) {
            self::definirPrincipal($id);
        }

        return $avertissement;
    }

    /** La référence chez le fournisseur devient un code de l'article (reconnu au scan et à la recherche), s'il est libre. */
    private static function codeFournisseur(string $lienId, ?string $reference): ?string
    {
        if ($reference === null || $reference === '') {
            return null;
        }
        $lien = DB::table('achats.articles_fournisseurs as af')->join('achats.fournisseurs as f', 'f.id', '=', 'af.fournisseur_id')
            ->where('af.id', $lienId)->first(['af.article_id', 'f.nom']);
        $code = mb_strtoupper(trim($reference));
        $existant = DB::table('catalogue.codes_articles')->where('code', $code)->value('article_id');
        if ($existant === $lien->article_id) {
            return null;
        }
        if ($existant !== null || DB::table('catalogue.articles')->where('reference', $code)->where('id', '<>', $lien->article_id)->exists()) {
            return "Le code {$code} désigne déjà un autre article : il n'est pas reconnu au scan pour celui-ci.";
        }
        DB::table('catalogue.codes_articles')->insert(['id' => (string) Str::uuid(), 'article_id' => $lien->article_id, 'code' => $code,
            'origine' => 'FOURNISSEUR', 'commentaire' => "Référence chez {$lien->nom}"]);

        return null;
    }

    private static function definirPrincipal(string $id): void
    {
        $lien = DB::table('achats.articles_fournisseurs')->where('id', $id)->first(['article_id', 'fournisseur_id']);
        DB::table('achats.articles_fournisseurs')->where('article_id', $lien->article_id)->where('id', '<>', $id)->where('principal', true)
            ->update(['principal' => false]);
        DB::table('achats.articles_fournisseurs')->where('id', $id)->update(['principal' => true]);
        DB::table('catalogue.articles')->where('id', $lien->article_id)->update(['fournisseur_id' => $lien->fournisseur_id]);
    }

    private function lire(string $id): array
    {
        return self::sortie(self::requete()->where('af.id', $id)->first());
    }

    private static function requete(): Builder
    {
        return DB::table('achats.articles_fournisseurs as af')
            ->join('catalogue.articles as a', 'a.id', '=', 'af.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->join('achats.fournisseurs as f', 'f.id', '=', 'af.fournisseur_id')
            ->select('af.*', 'a.reference', 'a.designation', 'a.mode_suivi', 'u.code as unite', 'f.code as fournisseur_code', 'f.nom as fournisseur');
    }

    private static function exigerGestion(Connecte $c): void
    {
        if (! $c->droits()->a('catalogue.articles.gerer') && ! $c->droits()->a('achats.fournisseurs.gerer')) {
            throw ErreurMetier::interdit('Il faut gérer les articles ou les fournisseurs pour modifier leurs liens.');
        }
    }
}
