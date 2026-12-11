<?php

namespace App\Modules\Catalogue\Services;

use App\Modules\Achats\Services\ArticlesFournisseurs;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\CodeArticle;
use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Règles du catalogue : unités, familles, articles, codes alternatifs, recherche. */
class Catalogue
{
    private const CHAMPS_ARTICLE = ['reference', 'designation', 'description', 'famille_id', 'fournisseur_id', 'unite_id', 'type_article',
        'mode_suivi', 'perissable', 'code_barres', 'marque', 'modele', 'reference_fabricant', 'actif'];

    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ unités
    public function creerUnite(Connecte $c, array $d): Unite
    {
        $code = Texte::code($d['code']);
        if (Unite::where('code', $code)->exists()) {
            throw ErreurMetier::conflit("L'unité « {$code} » existe déjà.", 'UNITE_EXISTANTE');
        }

        return DB::transaction(function () use ($c, $d, $code) {
            $u = Unite::create(['code' => $code, 'nom' => Texte::nettoyer($d['nom']), 'decimales' => $d['decimales'] ?? 0,
                                'actif' => $d['actif'] ?? true])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'unite', $u->id, apres: $u->only(['code', 'nom', 'decimales', 'actif']));

            return $u;
        });
    }

    public function modifierUnite(Connecte $c, Unite $u, array $d): Unite
    {
        $avant = $u->only(['nom', 'decimales', 'actif']);
        if (isset($d['decimales']) && $d['decimales'] < $u->decimales && Article::where('unite_id', $u->id)->exists()) {
            throw ErreurMetier::regle('UNITE_UTILISEE', 'Des articles utilisent cette unité : on ne peut pas réduire le nombre de '
                .'décimales (des quantités existantes deviendraient fausses).');
        }
        if (array_key_exists('nom', $d)) {
            $d['nom'] = Texte::nettoyer($d['nom']);
        }

        return DB::transaction(function () use ($c, $u, $d, $avant) {
            $u->fill(array_intersect_key($d, array_flip(['nom', 'decimales', 'actif'])))->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'unite', $u->id, $avant, $u->only(['nom', 'decimales', 'actif']));

            return $u;
        });
    }

    // ------------------------------------------------------------------ familles
    /** Deux niveaux seulement : famille > sous-famille. */
    private function controlerParent(?Famille $famille, ?string $parentId): void
    {
        if ($parentId === null) {
            return;
        }
        $parent = Famille::find($parentId) ?? throw ErreurMetier::introuvable('Famille parente introuvable.');
        if ($parent->parent_id !== null) {
            throw ErreurMetier::regle('NIVEAU_FAMILLE', 'Une sous-famille ne peut pas avoir elle-même de sous-familles '
                .'(deux niveaux : famille et sous-famille).');
        }
        if ($famille !== null) {
            if ($parent->id === $famille->id) {
                throw ErreurMetier::regle('NIVEAU_FAMILLE', 'Une famille ne peut pas être sa propre famille parente.');
            }
            if (Famille::where('parent_id', $famille->id)->exists()) {
                throw ErreurMetier::regle('NIVEAU_FAMILLE', 'Cette famille a des sous-familles : elle ne peut pas devenir une sous-famille.');
            }
        }
    }

    public function creerFamille(Connecte $c, array $d): Famille
    {
        $code = Texte::code($d['code']);
        if (Famille::where('code', $code)->exists()) {
            throw ErreurMetier::conflit("La famille « {$code} » existe déjà.", 'FAMILLE_EXISTANTE');
        }
        $this->controlerParent(null, $d['parent_id'] ?? null);

        return DB::transaction(function () use ($c, $d, $code) {
            $f = Famille::create(['code' => $code, 'nom' => Texte::nettoyer($d['nom']), 'parent_id' => $d['parent_id'] ?? null,
                                  'actif' => $d['actif'] ?? true])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'famille', $f->id, apres: $f->only(['code', 'nom', 'parent_id', 'actif']));

            return $f;
        });
    }

    public function modifierFamille(Connecte $c, Famille $f, array $d): Famille
    {
        $avant = $f->only(['nom', 'parent_id', 'actif']);
        if (array_key_exists('parent_id', $d)) {
            $this->controlerParent($f, $d['parent_id']);
        }
        if (array_key_exists('nom', $d)) {
            $d['nom'] = Texte::nettoyer($d['nom']);
        }

        return DB::transaction(function () use ($c, $f, $d, $avant) {
            $f->fill(array_intersect_key($d, array_flip(['nom', 'parent_id', 'actif'])))->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'famille', $f->id, $avant, $f->only(['nom', 'parent_id', 'actif']));

            return $f;
        });
    }

    /** Arbre des familles avec le nombre d'articles de chacune. */
    public function arbreFamilles(bool $activesSeulement): array
    {
        $familles = Famille::query()->when($activesSeulement, fn ($q) => $q->where('actif', true))->orderBy('nom')->get();
        $comptes = Article::query()->selectRaw('famille_id, count(*) as n')->whereNotNull('famille_id')->groupBy('famille_id')
            ->pluck('n', 'famille_id');
        $noeud = fn (Famille $f) => ['id' => $f->id, 'code' => $f->code, 'nom' => $f->nom, 'parent_id' => $f->parent_id,
                                     'actif' => $f->actif, 'nb_articles' => (int) ($comptes[$f->id] ?? 0), 'sous_familles' => []];
        $racines = [];
        foreach ($familles->whereNull('parent_id') as $f) {
            $n = $noeud($f);
            foreach ($familles->where('parent_id', $f->id) as $sf) {
                $n['sous_familles'][] = $noeud($sf);
            }
            $racines[] = $n;
        }

        return $racines;
    }

    // ------------------------------------------------------------------ articles
    /** Un code (référence, code-barres ou code alternatif) ne peut désigner qu'un seul article. */
    private function codeLibre(string $code, ?string $saufArticle = null): void
    {
        $occupe = Article::query()
            ->when($saufArticle, fn ($q) => $q->where('id', '!=', $saufArticle))
            ->where(fn ($q) => $q->where('reference', $code)->orWhere('code_barres', $code)
                ->orWhereHas('codes', fn ($c) => $c->where('code', $code)))
            ->value('reference')
            // … ni le code-barres d'un carton
            ?? DB::table('catalogue.conditionnements as k')->join('catalogue.articles as a', 'a.id', '=', 'k.article_id')
                ->where('k.code_barres', $code)->when($saufArticle, fn ($q) => $q->where('a.id', '!=', $saufArticle))->value('a.reference');
        if ($occupe) {
            throw ErreurMetier::conflit("Le code « {$code} » désigne déjà l'article {$occupe}.", 'CODE_DEJA_UTILISE', ['article' => $occupe]);
        }
    }

    private static function codeBarres(?string $v): ?string
    {
        $v = $v === null ? null : preg_replace('/\s+/', '', $v);

        return $v === '' ? null : $v;
    }

    private function texteRecherche(Article $a): string
    {
        $morceaux = [$a->reference, $a->designation, $a->marque, $a->modele, $a->reference_fabricant, $a->code_barres,
                     ...$a->codes()->pluck('code')->all()];

        return Texte::pourRecherche(implode(' ', array_filter($morceaux)));
    }

    private function controlerUnite(?string $uniteId): void
    {
        if ($uniteId === null) {
            return;
        }
        $u = Unite::find($uniteId) ?? throw ErreurMetier::introuvable('Unité introuvable.');
        if (! $u->actif) {
            throw ErreurMetier::regle('UNITE_INACTIVE', "L'unité « {$u->code} » est désactivée.");
        }
    }

    public function creerArticle(Connecte $c, array $d): Article
    {
        $reference = Texte::code($d['reference']);
        $codeBarres = self::codeBarres($d['code_barres'] ?? null);
        $alternatifs = array_map(fn ($x) => ['code' => Texte::code($x['code']), 'origine' => $x['origine'] ?? 'ANCIEN',
                                             'commentaire' => Texte::nettoyer($x['commentaire'] ?? null)], $d['codes'] ?? []);
        $tous = [$reference, ...array_filter([$codeBarres]), ...array_column($alternatifs, 'code')];
        if (count($tous) !== count(array_unique($tous))) {
            throw ErreurMetier::regle('CODES_EN_DOUBLE', 'Le même code est saisi deux fois pour cet article.');
        }
        foreach ($tous as $code) {
            $this->codeLibre($code);
        }
        $this->controlerUnite($d['unite_id']);
        $modeSuivi = $d['mode_suivi'] ?? 'AUCUN';
        if (($d['perissable'] ?? false) && $modeSuivi !== 'LOT') {
            throw ErreurMetier::regle('PERISSABLE_SANS_LOT', 'Un article périssable doit être suivi par lot (pour gérer les dates de péremption).');
        }

        return DB::transaction(function () use ($c, $d, $reference, $codeBarres, $alternatifs, $modeSuivi) {
            $a = Article::create([
                'reference' => $reference,
                'designation' => Texte::nettoyer($d['designation']),
                'description' => isset($d['description']) ? (trim($d['description']) ?: null) : null,
                'famille_id' => $d['famille_id'] ?? null,
                'fournisseur_id' => $d['fournisseur_id'] ?? null,
                'unite_id' => $d['unite_id'],
                'type_article' => $d['type_article'] ?? 'CONSOMMABLE',
                'mode_suivi' => $modeSuivi,
                'perissable' => (bool) ($d['perissable'] ?? false),
                'code_barres' => $codeBarres,
                'marque' => Texte::nettoyer($d['marque'] ?? null),
                'modele' => Texte::nettoyer($d['modele'] ?? null),
                'reference_fabricant' => Texte::nettoyer($d['reference_fabricant'] ?? null),
                'actif' => true,
            ]);
            foreach ($alternatifs as $x) {
                $a->codes()->create($x);
            }
            $a->forceFill(['texte_recherche' => $this->texteRecherche($a)])->save();
            $a->refresh();
            if ($a->fournisseur_id) {
                ArticlesFournisseurs::principal($a->id, $a->fournisseur_id);   // le fournisseur habituel devient le lien principal
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'article', $a->id,
                apres: [...$a->only(self::CHAMPS_ARTICLE), 'codes' => array_column($alternatifs, 'code')]);

            return $a;
        });
    }

    public function modifierArticle(Connecte $c, Article $a, array $d): Article
    {
        $avant = $a->only(self::CHAMPS_ARTICLE);
        foreach (['designation', 'marque', 'modele', 'reference_fabricant'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $d[$champ] = Texte::nettoyer($d[$champ]);
            }
        }
        if (array_key_exists('code_barres', $d)) {
            $d['code_barres'] = self::codeBarres($d['code_barres']);
            if ($d['code_barres']) {
                $this->codeLibre($d['code_barres'], $a->id);
            }
        }
        if (array_key_exists('unite_id', $d)) {
            $this->controlerUnite($d['unite_id']);
        }
        $sensibles = array_filter(['unite_id', 'mode_suivi'], fn ($ch) => array_key_exists($ch, $d) && $d[$ch] !== $a->{$ch});
        if ($sensibles && ($raison = Utilisation::raison($a->id))) {
            throw new ErreurMetier('ARTICLE_UTILISE', "Cet article est déjà utilisé : son unité et son mode de suivi ne peuvent plus "
                ."changer ({$raison}).", 409);
        }
        $perissable = $d['perissable'] ?? $a->perissable;
        if ($perissable && ($d['mode_suivi'] ?? $a->mode_suivi) !== 'LOT') {
            throw ErreurMetier::regle('PERISSABLE_SANS_LOT', 'Un article périssable doit être suivi par lot (pour gérer les dates de péremption).');
        }

        return DB::transaction(function () use ($c, $a, $d, $avant) {
            $a->fill(array_intersect_key($d, array_flip(['designation', 'description', 'famille_id', 'fournisseur_id', 'unite_id', 'type_article',
                'mode_suivi', 'perissable', 'code_barres', 'marque', 'modele', 'reference_fabricant', 'actif'])));
            $a->texte_recherche = $this->texteRecherche($a);
            $a->save();
            if (($d['fournisseur_id'] ?? null) !== null) {
                ArticlesFournisseurs::principal($a->id, $a->fournisseur_id);
            }
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'article', $a->id, $avant, $a->only(self::CHAMPS_ARTICLE));

            return $a;
        });
    }

    public function supprimerArticle(Connecte $c, Article $a): void
    {
        if ($raison = Utilisation::raison($a->id)) {
            throw ErreurMetier::conflit("Cet article est utilisé ({$raison}) : il ne peut pas être supprimé. Désactivez-le plutôt.",
                'ARTICLE_UTILISE');
        }
        DB::transaction(function () use ($c, $a) {
            $this->journal->ecrire($c->id(), 'SUPPRESSION', 'article', $a->id, $a->only(self::CHAMPS_ARTICLE));
            $a->delete();
        });
    }

    public function ajouterCode(Connecte $c, Article $a, array $d): Article
    {
        $code = Texte::code($d['code']);
        $this->codeLibre($code);

        return DB::transaction(function () use ($c, $a, $d, $code) {
            $a->codes()->create(['code' => $code, 'origine' => $d['origine'] ?? 'ANCIEN', 'commentaire' => Texte::nettoyer($d['commentaire'] ?? null)]);
            $a->forceFill(['texte_recherche' => $this->texteRecherche($a)])->save();
            $this->journal->ecrire($c->id(), 'AJOUT_CODE', 'article', $a->id, apres: ['code' => $code, 'origine' => $d['origine'] ?? 'ANCIEN']);

            return $a;
        });
    }

    public function retirerCode(Connecte $c, Article $a, string $codeId): Article
    {
        $code = $a->codes()->where('id', $codeId)->first() ?? throw ErreurMetier::introuvable('Code introuvable.');

        return DB::transaction(function () use ($c, $a, $code) {
            $code->delete();
            $a->forceFill(['texte_recherche' => $this->texteRecherche($a)])->save();
            $this->journal->ecrire($c->id(), 'RETRAIT_CODE', 'article', $a->id, ['code' => $code->code, 'origine' => $code->origine]);

            return $a;
        });
    }

    /**
     * Recherche : chaque mot doit apparaître (référence, désignation, marque, codes…), sans tenir compte des accents ni
     * de l'ordre des mots. Une famille inclut ses sous-familles. Les références qui commencent par la recherche passent en tête.
     */
    public function rechercher(array $filtres): Builder
    {
        // Unité, famille et fournisseur joints dans la même requête (au lieu de 3 requêtes de chargement en plus) :
        // la base est distante, chaque aller-retour compte. Le contrôleur rattache ces colonnes comme relations.
        $q = Article::query()
            ->join('catalogue.unites as ju', 'ju.id', '=', 'catalogue.articles.unite_id')
            ->leftJoin('catalogue.familles as jf', 'jf.id', '=', 'catalogue.articles.famille_id')
            ->leftJoin('achats.fournisseurs as jfo', 'jfo.id', '=', 'catalogue.articles.fournisseur_id')
            ->select('catalogue.articles.*', 'ju.code as j_unite_code', 'ju.decimales as j_unite_decimales',
                'jf.code as j_famille_code', 'jf.nom as j_famille_nom', 'jfo.code as j_fournisseur_code', 'jfo.nom as j_fournisseur_nom');
        $recherche = $filtres['recherche'] ?? null;
        foreach (array_filter(explode(' ', Texte::pourRecherche($recherche))) as $terme) {
            $q->where('catalogue.articles.texte_recherche', 'like', '%'.addcslashes($terme, '%_\\').'%');
        }
        if ($f = $filtres['famille_id'] ?? null) {
            $q->where(fn ($w) => $w->where('catalogue.articles.famille_id', $f)->orWhereIn('catalogue.articles.famille_id', Famille::where('parent_id', $f)->select('id')));
        }
        if ($f = $filtres['fournisseur_id'] ?? null) {
            $q->where('catalogue.articles.fournisseur_id', $f);
        }
        if (filter_var($filtres['sans_fournisseur'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $q->whereNull('catalogue.articles.fournisseur_id');                         // à compléter (articles importés avant le rattachement)
        }
        foreach (['type_article', 'mode_suivi'] as $champ) {
            if ($v = $filtres[$champ] ?? null) {
                $q->where("catalogue.articles.{$champ}", $v);
            }
        }
        $actif = $filtres['actif'] ?? 'oui';
        if ($actif !== 'tous') {
            $q->where('catalogue.articles.actif', $actif === 'oui');
        }
        if ($recherche && trim($recherche) !== '') {
            $q->orderByRaw('case when catalogue.articles.reference like ? then 0 else 1 end', [addcslashes(Texte::code($recherche), '%_\\').'%']);
        }

        return $q->orderBy('catalogue.articles.reference');
    }

    /** Retrouve un article par sa référence, son code-barres ou un code alternatif (lecture à la douchette). */
    /**
     * Article désigné par un code lu ou saisi : référence, code-barres, ancien code, ou code-barres d'un conditionnement
     * (carton). Renvoie [article, correspondance, conditionnement ou null].
     */
    public function parCode(string $valeur): array
    {
        $brut = trim($valeur);
        foreach (array_unique([Texte::code($brut), preg_replace('/\s+/', '', $brut)]) as $candidat) {
            if ($a = Article::where('reference', $candidat)->first()) {
                return [$a, 'REFERENCE', null];
            }
            if ($a = Article::where('code_barres', $candidat)->first()) {
                return [$a, 'CODE_BARRES', null];
            }
            if ($c = CodeArticle::where('code', $candidat)->first()) {
                return [Article::findOrFail($c->article_id), $c->origine, null];
            }
        }
        if ($k = Conditionnements::parCode($brut)) {
            return [Article::findOrFail($k->article_id), 'CONDITIONNEMENT', Conditionnements::sortie($k)];
        }
        throw new ErreurMetier('CODE_INCONNU', "Aucun article ne correspond au code « {$brut} ».", 404);
    }
}
