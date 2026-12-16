<?php

namespace App\Modules\Documents\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Pdf\Image;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;

/**
 * Personnalisation des documents imprimés (Paramétrage → Documents), sans toucher au code ni au fichier .env :
 *  - général : société, service, adresse, contact, pieds de page, couleur, logo, code QR (et l'adresse qu'il ouvre) ;
 *  - par modèle de document : titre, libellés des zones de signature, texte en bas du document, pied de page.
 *
 * Les valeurs vivent dans la base (table socle.documents_reglages, le logo aussi) : elles survivent aux redéploiements,
 * même sur un hébergement sans disque durable. Sans réglage, on reprend config/documents.php (.env), comme avant.
 */
class ReglagesDocuments
{
    public const PERMISSION = 'admin.documents.personnaliser';

    /** Modèles personnalisables : clé => [libellé, titre par défaut, signatures par défaut] */
    public const MODELES = [
        'bon_entree' => ['Bon d\'entrée', 'Bon d\'entrée', ['Magasinier', 'Livreur', 'Visa du chef magasin']],
        'bon_sortie' => ['Bon de sortie', 'Bon de sortie', ['Magasinier', 'Bénéficiaire', 'Visa du responsable']],
        'transfert' => ['Bons de transfert (expédition et réception)', null, ['Expéditeur', 'Transporteur', 'Réceptionnaire']],
        'bon_stock' => ['Autres bons du stock (ajustement, déplacement, annulation)', null, ['Établi par', 'Approuvé par']],
        'bon_commande' => ['Bon de commande', 'Bon de commande', ['Établi par', 'Validé par', 'Accusé de réception du fournisseur']],
        'bordereau' => ['Bordereau de livraison', 'Bordereau de livraison', ['Expéditeur (magasin)', 'Chauffeur', 'Destinataire']],
        'inventaire' => ['Feuille et écarts d\'inventaire', null, ['Compteur', 'Contrôleur']],
        'demande' => ['Demande de matériel', 'Demande de matériel', ['Demandeur', 'Chef de service', 'Logistique']],
        'retour' => ['Bon de retour fournisseur', 'Bon de retour fournisseur', ['Magasinier', 'Transporteur', 'Réception par le fournisseur']],
        'consultation' => ['Tableau comparatif des offres', null, ['Acheteur', 'Responsable logistique', 'Direction']],
        'pret' => ['Fiche de prêt ou de décharge de matériel', 'Fiche de prêt de matériel', ['Remis par (magasin)', 'Emprunteur', 'Retour constaté par']],
    ];

    private const LONGUEURS = ['societe' => 120, 'service' => 120, 'adresse' => 250, 'contact' => 250, 'pied' => 200, 'pied_2' => 250,
        'adresse_application' => 200];

    private ?array $general = null;

    private ?array $modeles = null;

    private Image|false|null $logo = null;

    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ lecture

    /** Tous les réglages, pour l'écran de personnalisation. */
    public function tout(): array
    {
        $modeles = [];
        foreach (self::MODELES as $cle => [$libelle, $titre, $signatures]) {
            $modeles[] = ['cle' => $cle, 'libelle' => $libelle, 'titre_defaut' => $titre, 'signatures_defaut' => $signatures,
                ...$this->modele($cle)];
        }
        $logo = DB::table('socle.documents_reglages')->where('cle', 'general')->first(['logo_type', 'modifie_le']);

        return ['general' => $this->general(), 'modeles' => $modeles, 'logo' => $logo?->logo_type !== null,
            'logo_version' => $logo?->modifie_le, 'adresse_application_defaut' => self::adresseParDefaut()];
    }

    public function general(): array
    {
        if ($this->general !== null) {
            return $this->general;
        }
        $base = config('documents.entete', []);
        $valeurs = $this->valeurs('general');

        return $this->general = [
            'societe' => $valeurs['societe'] ?? ($base['societe'] ?? ''),
            'service' => $valeurs['service'] ?? ($base['service'] ?? ''),
            'adresse' => $valeurs['adresse'] ?? ($base['adresse'] ?? ''),
            'contact' => $valeurs['contact'] ?? '',
            'pied' => $valeurs['pied'] ?? ($base['pied'] ?? ''),
            'pied_2' => $valeurs['pied_2'] ?? '',
            'couleur' => $valeurs['couleur'] ?? null,
            'qr' => (bool) ($valeurs['qr'] ?? true),
            'adresse_application' => $valeurs['adresse_application'] ?? '',
            'etiquettes_qr' => (bool) ($valeurs['etiquettes_qr'] ?? false),
        ];
    }

    public function modele(string $cle): array
    {
        $this->modeles ??= DB::table('socle.documents_reglages')->where('cle', '<>', 'general')->pluck('valeurs', 'cle')
            ->map(fn ($v) => json_decode((string) $v, true) ?: [])->all();
        $v = $this->modeles[$cle] ?? [];

        return ['titre' => $v['titre'] ?? null, 'signatures' => $v['signatures'] ?? null, 'texte_bas' => $v['texte_bas'] ?? null,
            'pied' => $v['pied'] ?? null];
    }

    // ------------------------------------------------------------------ pour les documents

    /**
     * En-tête et pied d'un document (pour Feuille) ; $chemin = sa page dans l'application (/stock/bons/…) pour le code QR.
     */
    public function entete(string $modele, ?string $chemin = null): array
    {
        $g = $this->general();
        $m = $this->modele($modele);

        return ['societe' => $g['societe'], 'service' => $g['service'], 'adresse' => $g['adresse'], 'contact' => $g['contact'],
            'pied' => $m['pied'] ?? $g['pied'], 'pied_2' => $g['pied_2'], 'couleur' => $g['couleur'], 'logo' => $this->image(),
            'qr' => $chemin !== null ? $this->lien($chemin) : null];
    }

    public function titre(string $modele, string $defaut): string
    {
        return $this->modele($modele)['titre'] ?? $defaut;
    }

    /**
     * Zones de signature : les libellés personnalisés remplacent ceux par défaut ; les noms déjà connus (magasinier qui a
     * saisi, bénéficiaire…) restent à leur place.
     *
     * @param  list<array{0: string, 1?: string|null}>  $defaut
     */
    public function signatures(string $modele, array $defaut): array
    {
        $libelles = $this->modele($modele)['signatures'];
        if (! is_array($libelles) || $libelles === []) {
            return $defaut;
        }

        return array_map(fn ($libelle, $i) => [$libelle, $defaut[$i][1] ?? null], $libelles, array_keys($libelles));
    }

    public function texteBas(string $modele): ?string
    {
        return $this->modele($modele)['texte_bas'];
    }

    /** Adresse complète ouverte par le code QR, ou null si le code QR est désactivé. */
    public function lien(string $chemin): ?string
    {
        $g = $this->general();
        if (! $g['qr']) {
            return null;
        }
        $base = rtrim($g['adresse_application'] ?: self::adresseParDefaut(), '/');

        return $base === '' ? null : $base.'/'.ltrim($chemin, '/');
    }

    public function etiquettesAvecQr(): bool
    {
        return $this->general()['etiquettes_qr'] && $this->general()['qr'];
    }

    public function image(): ?Image
    {
        if ($this->logo === null) {
            $r = DB::table('socle.documents_reglages')->where('cle', 'general')->whereNotNull('logo')->first(['logo']);
            $contenu = $r ? self::octets($r->logo) : null;
            try {
                $this->logo = $contenu !== null ? Image::depuis($contenu) : false;
            } catch (ErreurMetier) {
                $this->logo = false;              // un logo devenu illisible ne bloque pas l'impression
            }
        }

        return $this->logo ?: null;
    }

    /** @return array{contenu: string, type: string}|null */
    public function fichierLogo(): ?array
    {
        $r = DB::table('socle.documents_reglages')->where('cle', 'general')->whereNotNull('logo')->first(['logo', 'logo_type']);

        return $r ? ['contenu' => (string) self::octets($r->logo), 'type' => $r->logo_type] : null;
    }

    // ------------------------------------------------------------------ écriture

    public function enregistrer(Connecte $c, array $d): array
    {
        $c->droits()->exiger(self::PERMISSION);
        $avant = $this->tout();
        DB::transaction(function () use ($c, $d) {
            if (isset($d['general'])) {
                $g = $d['general'];
                $valeurs = [];
                foreach (self::LONGUEURS as $champ => $max) {
                    if (array_key_exists($champ, $g)) {
                        $valeurs[$champ] = mb_substr(trim((string) ($g[$champ] ?? '')), 0, $max);
                    }
                }
                if (array_key_exists('couleur', $g)) {
                    $couleur = trim((string) $g['couleur']);
                    if ($couleur !== '' && ! preg_match('/^#[0-9a-fA-F]{6}$/', $couleur)) {
                        throw ErreurMetier::regle('COULEUR_INVALIDE', 'Couleur attendue au format #RRGGBB.');
                    }
                    $valeurs['couleur'] = $couleur === '' ? null : strtoupper($couleur);
                }
                if (($valeurs['adresse_application'] ?? '') !== '' && ! preg_match('#^https?://[^\s/]+#i', $valeurs['adresse_application'])) {
                    throw ErreurMetier::regle('ADRESSE_INVALIDE', "L'adresse de l'application doit commencer par https://");
                }
                foreach (['qr', 'etiquettes_qr'] as $b) {
                    if (array_key_exists($b, $g)) {
                        $valeurs[$b] = (bool) $g[$b];
                    }
                }
                $this->ecrire($c, 'general', [...$this->valeurs('general'), ...$valeurs]);
            }
            foreach ($d['modeles'] ?? [] as $cle => $m) {
                if (! isset(self::MODELES[$cle])) {
                    throw ErreurMetier::regle('MODELE_INCONNU', "Modèle de document « {$cle} » inconnu.");
                }
                $signatures = array_values(array_filter(array_map(fn ($s) => mb_substr(trim((string) $s), 0, 60), (array) ($m['signatures'] ?? [])),
                    fn ($s) => $s !== ''));
                if (count($signatures) > 4) {
                    throw ErreurMetier::regle('TROP_DE_SIGNATURES', 'Au plus 4 zones de signature par document.');
                }
                $vide = fn ($v, int $max) => ($t = mb_substr(trim((string) ($v ?? '')), 0, $max)) === '' ? null : $t;
                $this->ecrire($c, $cle, ['titre' => $vide($m['titre'] ?? null, 80), 'signatures' => $signatures ?: null,
                    'texte_bas' => $vide($m['texte_bas'] ?? null, 1500), 'pied' => $vide($m['pied'] ?? null, 200)]);
            }
        });
        $this->general = $this->modeles = null;
        $apres = $this->tout();
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'documents_reglages', null, $avant, $apres);

        return $apres;
    }

    public function enregistrerLogo(Connecte $c, string $contenu): array
    {
        $c->droits()->exiger(self::PERMISSION);
        $image = Image::depuis($contenu);                // refuse ce qui ne s'imprimerait pas
        $type = str_starts_with($contenu, "\xFF\xD8") ? 'image/jpeg' : 'image/png';
        DB::table('socle.documents_reglages')->insertOrIgnore(['cle' => 'general', 'valeurs' => '{}']);
        DB::update("update socle.documents_reglages set logo = decode(?, 'base64'), logo_type = ?, modifie_le = now(), modifie_par = ?
                     where cle = 'general'", [base64_encode($contenu), $type, $c->id()]);
        $this->logo = null;
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'documents_reglages', null, null,
            ['logo' => "{$image->largeur} × {$image->hauteur} px ({$type})"]);

        return $this->tout();
    }

    public function supprimerLogo(Connecte $c): array
    {
        $c->droits()->exiger(self::PERMISSION);
        DB::table('socle.documents_reglages')->where('cle', 'general')
            ->update(['logo' => null, 'logo_type' => null, 'modifie_le' => now(), 'modifie_par' => $c->id()]);
        $this->logo = null;
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'documents_reglages', null, ['logo' => 'présent'], ['logo' => 'supprimé']);

        return $this->tout();
    }

    // ------------------------------------------------------------------ outils

    private function valeurs(string $cle): array
    {
        $v = DB::table('socle.documents_reglages')->where('cle', $cle)->value('valeurs');

        return $v ? (json_decode((string) $v, true) ?: []) : [];
    }

    private function ecrire(Connecte $c, string $cle, array $valeurs): void
    {
        DB::table('socle.documents_reglages')->updateOrInsert(['cle' => $cle],
            ['valeurs' => json_encode($valeurs, JSON_UNESCAPED_UNICODE), 'modifie_le' => now(), 'modifie_par' => $c->id()]);
    }

    /** bytea lu par PDO : ressource (flux) ou chaîne selon la configuration. */
    private static function octets(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }

        return is_resource($v) ? (string) stream_get_contents($v) : (string) $v;
    }

    /** Sans adresse réglée : celle de la page qui a demandé le document (le web), sinon APP_URL. */
    private static function adresseParDefaut(): string
    {
        $origine = request()?->headers->get('Origin') ?: request()?->headers->get('Referer');
        if ($origine && preg_match('#^(https?://[^/]+)#i', $origine, $m)) {
            return $m[1];
        }

        return rtrim((string) config('app.url'), '/');
    }
}
