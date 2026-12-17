<?php

namespace App\Modules\Documents\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;

/**
 * Personnalisation de la page de connexion (Paramétrage → Page de connexion) : nom de l'application, textes, couleurs,
 * logo, image de fond du panneau, contacts d'assistance, annonce (maintenance…). Lue sans être connecté : elle ne contient rien de confidentiel.
 * Gardée dans socle.documents_reglages (lignes « connexion » et « connexion_fond »), comme les réglages des documents.
 */
class PageConnexion
{
    public const DEFAUTS = [
        'nom_application' => 'LOGISTIQUE',
        'sigle' => 'CT',
        'titre_formulaire' => 'Connexion',
        'sous_titre_formulaire' => 'Saisissez votre identifiant et votre mot de passe.',
        'aide' => "Mot de passe oublié ou compte bloqué ? Contactez l'administrateur de l'application.",
        'titre_panneau' => 'Logistique',
        'sous_titre_panneau' => 'Congo Telecom',
        'texte_panneau' => 'Stock, demandes de matériel, achats, parc automobile et équipements, sur les sept sites, depuis le PC, la tablette ou le téléphone.',
        'couleur_1' => '#3D8BFD',
        'couleur_2' => '#0B63E5',
        'annonce' => '',
        'contacts' => '',
        'annonce_niveau' => 'info',
    ];

    private const LONGUEURS = ['nom_application' => 30, 'sigle' => 12, 'titre_formulaire' => 60, 'sous_titre_formulaire' => 200,
        'aide' => 300, 'titre_panneau' => 60, 'sous_titre_panneau' => 80, 'texte_panneau' => 500, 'annonce' => 300,
        'contacts' => 400];

    /** Textes qu'on peut laisser vides pour ne rien afficher (les autres reprennent leur valeur d'origine). */
    private const EFFACABLES = ['annonce', 'contacts', 'titre_panneau', 'sous_titre_panneau', 'texte_panneau', 'sous_titre_formulaire', 'aide'];

    private const MAX_LOGO = 1024 * 1024;

    private const MAX_FOND = 2 * 1024 * 1024;

    public function __construct(private readonly Journal $journal) {}

    /** Ce que la page de connexion affiche (sans connexion). */
    public function lire(): array
    {
        $ligne = DB::table('socle.documents_reglages')->where('cle', 'connexion')->first(['valeurs', 'logo_type', 'modifie_le']);
        $valeurs = $ligne ? (json_decode((string) $ligne->valeurs, true) ?: []) : [];
        $fond = DB::table('socle.documents_reglages')->where('cle', 'connexion_fond')->whereNotNull('logo')->first(['modifie_le']);
        $r = [];
        foreach (self::DEFAUTS as $cle => $defaut) {
            $r[$cle] = array_key_exists($cle, $valeurs) && $valeurs[$cle] !== null ? $valeurs[$cle] : $defaut;
        }

        return [...$r, 'logo' => $ligne?->logo_type !== null && $ligne?->logo_type !== '', 'fond' => $fond !== null,
            'version' => substr(md5(($ligne?->modifie_le ?? '').'|'.($fond?->modifie_le ?? '')), 0, 10), 'defauts' => self::DEFAUTS];
    }

    public function enregistrer(Connecte $c, array $d): array
    {
        $c->droits()->exiger(ReglagesDocuments::PERMISSION);
        $avant = $this->lire();
        $valeurs = [];
        foreach (self::LONGUEURS as $champ => $max) {
            if (array_key_exists($champ, $d)) {
                $t = mb_substr(trim((string) ($d[$champ] ?? '')), 0, $max);
                $valeurs[$champ] = $t === '' && ! in_array($champ, self::EFFACABLES, true) ? null : $t;      // vide : valeur d'origine, ou rien
            }
        }
        foreach (['couleur_1', 'couleur_2'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $v = trim((string) $d[$champ]);
                if ($v !== '' && ! preg_match('/^#[0-9a-fA-F]{6}$/', $v)) {
                    throw ErreurMetier::regle('COULEUR_INVALIDE', 'Couleur attendue au format #RRGGBB.');
                }
                $valeurs[$champ] = $v === '' ? null : strtoupper($v);
            }
        }
        if (array_key_exists('annonce_niveau', $d)) {
            in_array($d['annonce_niveau'], ['info', 'alerte'], true) || throw ErreurMetier::regle('NIVEAU', 'Niveau d\'annonce inconnu.');
            $valeurs['annonce_niveau'] = $d['annonce_niveau'];
        }
        $existant = DB::table('socle.documents_reglages')->where('cle', 'connexion')->value('valeurs');
        $fusion = [...($existant ? (json_decode((string) $existant, true) ?: []) : []), ...$valeurs];
        DB::table('socle.documents_reglages')->updateOrInsert(['cle' => 'connexion'],
            ['valeurs' => json_encode($fusion, JSON_UNESCAPED_UNICODE), 'modifie_le' => now(), 'modifie_par' => $c->id()]);
        $apres = $this->lire();
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'page_connexion', null, array_diff_key($avant, ['defauts' => 1]),
            array_diff_key($apres, ['defauts' => 1]));

        return $apres;
    }

    /** $quoi : logo (PNG/JPEG/SVG non accepté, 1 Mo) ou fond (photo PNG/JPEG, 2 Mo). */
    public function enregistrerImage(Connecte $c, string $quoi, string $contenu): array
    {
        $c->droits()->exiger(ReglagesDocuments::PERMISSION);
        $type = self::typeImage($contenu) ?? throw ErreurMetier::regle('IMAGE_INVALIDE', 'Image PNG ou JPEG attendue.');
        strlen($contenu) <= ($quoi === 'fond' ? self::MAX_FOND : self::MAX_LOGO)
            || throw ErreurMetier::regle('IMAGE_TROP_LOURDE', $quoi === 'fond' ? 'Image de fond : 2 Mo au plus.' : 'Logo : 1 Mo au plus.');
        $cle = $quoi === 'fond' ? 'connexion_fond' : 'connexion';
        DB::table('socle.documents_reglages')->insertOrIgnore(['cle' => $cle, 'valeurs' => '{}']);
        DB::update("update socle.documents_reglages set logo = decode(?, 'base64'), logo_type = ?, modifie_le = now(), modifie_par = ? where cle = ?",
            [base64_encode($contenu), $type, $c->id(), $cle]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'page_connexion', null, null, [$quoi => $type.', '.round(strlen($contenu) / 1024).' Ko']);

        return $this->lire();
    }

    public function supprimerImage(Connecte $c, string $quoi): array
    {
        $c->droits()->exiger(ReglagesDocuments::PERMISSION);
        DB::table('socle.documents_reglages')->where('cle', $quoi === 'fond' ? 'connexion_fond' : 'connexion')
            ->update(['logo' => null, 'logo_type' => null, 'modifie_le' => now(), 'modifie_par' => $c->id()]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'page_connexion', null, [$quoi => 'présent'], [$quoi => 'supprimé']);

        return $this->lire();
    }

    /** @return array{contenu: string, type: string}|null */
    public function image(string $quoi): ?array
    {
        $r = DB::table('socle.documents_reglages')->where('cle', $quoi === 'fond' ? 'connexion_fond' : 'connexion')
            ->whereNotNull('logo')->first(['logo', 'logo_type']);
        if (! $r) {
            return null;
        }

        return ['contenu' => is_resource($r->logo) ? (string) stream_get_contents($r->logo) : (string) $r->logo, 'type' => $r->logo_type];
    }

    /** Type réel d'après les premiers octets (on ne se fie pas au nom du fichier). */
    private static function typeImage(string $contenu): ?string
    {
        return match (true) {
            str_starts_with($contenu, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($contenu, "\xFF\xD8\xFF") => 'image/jpeg',
            default => null,
        };
    }
}
