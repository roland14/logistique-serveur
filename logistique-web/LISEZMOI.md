# Logistique — application web

Écran unique pour tout le monde, sur PC, tablette et téléphone. Chacun ne voit que ce que ses droits permettent.
Le serveur est l'API Laravel (`logistique-laravel`) ; cette application ne parle qu'à elle.

## Ce que contient W01

- Connexion, changement obligatoire du mot de passe provisoire, changement volontaire.
- Déconnexion de tous les appareils.
- Menu construit à partir des permissions.
- Choix du site de travail, gardé sur l'appareil.
- Accueil « Ma journée » :
  - actions rapides ;
  - cartes « À faire » ;
  - alertes du stock du site ;
  - dernières notifications.
- Recherche universelle : article, carton `REF*CODE`, numéro de série, bon, transfert, demande, commande, immatriculation.
  - Si un seul élément correspond exactement, sa fiche s'ouvre directement.
- Scan :
  - douchette USB n'importe où dans l'application ;
  - appareil photo du téléphone ou de la tablette (en HTTPS seulement).
- Notifications : cloche avec pastille, liste, « tout marquer comme lu ».
- Mode sombre.
- Application installable (PWA).
- Déconnexion automatique après 60 minutes sans activité. Réglable dans `.env.local`.
- Les écrans des lots W02 à W09 affichent « bientôt disponible » avec le lot concerné.

## Lot W02 : stock

- **État du stock** : valeur au CUMP, articles à réapprovisionner, filtres, disponible réel (quarantaine et réservations déduites).
- **Fiche article** :
  - disponible par site, emplacements, lots et numéros de série ;
  - mouvements avec solde ;
  - étiquettes article et carton.
- **Saisie à la douchette** des entrées, des sorties et des expéditions de transfert :
  - chaque lecture ajoute l'article ;
  - un carton lu compte comme un carton ;
  - un numéro de série s'ajoute à la ligne active ;
  - bip et vibration à chaque lecture.
- **Brouillon gardé sur l'appareil** jusqu'à l'envoi. Un doublon probable est signalé et demande une confirmation.
- **Bons** : liste, détail, PDF, étiquettes, annulation avec motif.
- **Transferts** : liste, détail, réception avec écarts et motif, annulation.
- **Seuils mini/maxi** : quantités suggérées, modification.
- **Lots et péremptions**, et **traçabilité d'un numéro de série**.
- Nécessite le lot serveur **L025**.

## Lot W03 : demandes de matériel

- **Liste avec des onglets selon le rôle** : À approuver, À servir, Mes demandes, Toutes. Les urgentes viennent en premier.
- **Nouvelle demande** :
  - direction, demandeur, objet, priorité, date souhaitée ;
  - articles par recherche ou par scan ;
  - disponible au magasin affiché ;
  - brouillon gardé sur l'appareil.
- **Fiche de la demande** :
  - quantités demandée, approuvée, servie et reste ;
  - bons de sortie liés, historique, impression.
- **Approbation**, avec ajustement des quantités. Une autre personne que l'auteur doit approuver. Rejet avec motif.
- **Service au magasin** :
  - le reste à servir est proposé ;
  - scan des articles et des numéros de série ;
  - le bon de sortie est créé et lié à la demande ;
  - on peut servir en plusieurs fois.
- **Clôture du reste**, et **annulation** avec motif.
- Nécessite le lot serveur **L026** : chacun peut suivre ses propres demandes, même sans le droit de consulter tout le site.

## Pré-requis

- **Node.js 22.12 ou plus.** Le 24 LTS est conseillé : https://nodejs.org
- **L'API Laravel lancée** (`php artisan serve`, port 8000) avec les lots serveur **L024**, **L025** et **L026**.

## Démarrage (Windows, PowerShell)

1. Installer les dépendances : `npm install`
2. Copier les réglages : `Copy-Item .env.exemple .env.local`
3. Lancer : `npm run dev`
4. Ouvrir http://localhost:5173

En développement, Vite renvoie `/v1` vers `http://127.0.0.1:8000`. Il n'y a donc aucun réglage CORS à faire dans Laravel.

## Commandes

| Commande | Rôle |
|---|---|
| `npm run dev` | Développement, rechargement automatique |
| `npm run verifier` | Contrôle des types TypeScript |
| `npm run build` | Version de production dans `dist/` |
| `npm run apercu` | Essai local de la version de production |

## Production (plus tard, sur le VPS)

Nginx sert les fichiers de `dist/` et renvoie `/v1` et `/sante` vers PHP-FPM (Laravel). Il faut :

- une seule adresse en HTTPS. L'appareil photo l'exige, et l'installation sur téléphone aussi ;
- `try_files $uri /index.html;` pour que les adresses de l'application fonctionnent au rechargement.

## Organisation du code

```
src/api/        appels à l'API, renouvellement des jetons, types des réponses
src/auth/       connexion, droits (peut()), site de travail
src/config/     menu (permissions et lot de chaque écran), actions rapides
src/layout/     cadre commun : menu, barre du haut, barre du bas (téléphone)
src/scan/       douchette, appareil photo, ouverture d'un code scanné
src/pages/      écrans
src/theme.ts    couleurs et formes (style Horizon UI)
```

## Sécurité

- `.env.local` n'est jamais commité (voir `.gitignore`).
- Les droits affichés ne servent qu'à l'ergonomie : le serveur vérifie tout.
- Un seul renouvellement de jeton à la fois, même avec plusieurs onglets ouverts. Le serveur verrait sinon un vol de jeton et fermerait toutes les sessions.
