<?php

namespace Tests\Support;

use App\Commun\Dates;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Socle\Models\Site;
use Illuminate\Testing\TestResponse;

/**
 * Outils des tests du module Stock (à utiliser avec OutilsSocle).
 * preparerStock() crée un site d'essai et un magasinier connecté qui a les droits du stock sur ce site seulement.
 */
trait OutilsStock
{
    protected const TOUS_DROITS_STOCK = ['stock.consulter', 'stock.entree.saisir', 'stock.sortie.saisir', 'stock.annuler',
        'stock.emplacements.gerer', 'stock.ajustement.saisir', 'stock.deplacement.saisir', 'stock.quarantaine.liberer',
        'stock.transfert.expedier', 'stock.transfert.recevoir', 'stock.audit', 'stock.inventaire.gerer', 'stock.inventaire.compter',
        'stock.inventaire.valider', 'stock.cloture', 'stock.seuils.gerer', 'stock.reservations.ignorer'];

    protected Site $site;

    /** En-têtes du magasinier d'essai. */
    protected array $mag;

    protected function preparerStock(array $permissions = self::TOUS_DROITS_STOCK): void
    {
        $this->preparerSocle();
        $this->site = $this->creerSite();
        $this->mag = $this->connecterAvec($permissions, [$this->site]);
    }

    /** Crée un utilisateur avec ces droits sur ces sites (ou '*') et renvoie ses en-têtes de connexion. */
    protected function connecterAvec(array $permissions, array|string $sites): array
    {
        $u = $this->creerUtilisateur();
        $this->donnerRole($u, $this->creerRole($permissions), $sites);

        return $this->entetes($this->jeton($u->identifiant));
    }

    protected function article(string $unite = 'U', array $champs = []): Article
    {
        $reference = $this->code('ESSTK');

        return Article::create([
            'reference' => $reference,
            'designation' => 'Article stock essai',
            'unite_id' => Unite::where('code', $unite)->value('id'),
            'texte_recherche' => Texte::pourRecherche("{$reference} article stock essai"),
            ...$champs,
        ])->refresh();
    }

    /** @param  array<int, array>  $lignes  [['article_id' =>…, 'quantite' =>…, 'emplacement_id' =>…], …] */
    protected function entree(array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/stock/entrees', ['site_id' => $this->site->id, 'lignes' => $lignes, ...$champs], $entetes ?? $this->mag);
    }

    protected function sortie(array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/stock/sorties', ['site_id' => $this->site->id, 'lignes' => $lignes, ...$champs], $entetes ?? $this->mag);
    }

    protected function ajustement(string $nature, array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/stock/ajustements', ['site_id' => $this->site->id, 'nature' => $nature,
            'motif' => 'Constat du magasinier', 'lignes' => $lignes, ...$champs], $entetes ?? $this->mag);
    }

    protected function deplacement(string $nature, array $lignes, array $champs = [], ?array $entetes = null): TestResponse
    {
        return $this->postJson('/v1/stock/deplacements', ['site_id' => $this->site->id, 'nature' => $nature, 'lignes' => $lignes,
            ...$champs], $entetes ?? $this->mag);
    }

    protected function emplacement(string $prefixe, array $champs = []): array
    {
        return $this->postJson("/v1/stock/sites/{$this->site->id}/emplacements", ['code' => $this->code($prefixe), ...$champs], $this->mag)
            ->assertCreated()->json();
    }

    /** Emplacement GENERAL du site d'essai (ou d'un autre site). */
    protected function general(?string $siteId = null, ?array $entetes = null): array
    {
        $siteId ??= $this->site->id;

        return collect($this->getJson("/v1/stock/sites/{$siteId}/emplacements", $entetes ?? $this->mag)->assertOk()->json())
            ->firstWhere('code', 'GENERAL');
    }

    /** Quantité en stock d'un article sur le site d'essai (0 si aucune ligne). */
    protected function enStock(Article $a, ?string $emplacementId = null): float
    {
        $lignes = collect($this->getJson("/v1/stock/articles/{$a->id}/emplacements?site_id={$this->site->id}", $this->mag)
            ->assertOk()->json());
        if ($emplacementId) {
            $lignes = $lignes->where('emplacement_id', $emplacementId);
        }

        return (float) $lignes->sum('quantite');
    }

    /** Fin attendue du numéro d'un bon : « -26-00001 » pour le premier bon de l'année. */
    protected function suffixe(int $n): string
    {
        return sprintf('-%02d-%05d', Dates::aujourdhui()->year % 100, $n);
    }
}
