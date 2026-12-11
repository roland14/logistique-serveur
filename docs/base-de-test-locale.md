# Base de test locale

Les tests tournent aujourd'hui sur la base Supabase, en Irlande. Chaque requête fait l'aller-retour, ce qui donne 100 à 300 secondes par fichier de test, avec des coupures réseau. Sur une base PostgreSQL installée sur le poste, les mêmes tests prennent **quelques secondes** et ne coupent plus.

La base de travail (Supabase, fichier `.env`) ne change pas. Seuls les tests (fichier `.env.testing`) vont sur la base locale.

## 1. Installer PostgreSQL sur le poste

1. Téléchargez l'installateur **PostgreSQL 16** pour Windows (EDB) depuis postgresql.org.
2. Installez-le avec les choix par défaut, sur le port **5432**. Notez le mot de passe donné au compte `postgres`. Vous pouvez ne pas cocher « Stack Builder ».
3. Vérifiez l'installation :

```powershell
& "C:\Program Files\PostgreSQL\16\bin\psql.exe" -U postgres -c "select version();"
```

## 2. Créer la base de test

```powershell
& "C:\Program Files\PostgreSQL\16\bin\psql.exe" -U postgres -c "create database logistique_test;"
```

## 3. Diriger les tests vers cette base

Ouvrez `.env.testing` et remplacez **seulement** ces lignes. Gardez une copie de l'ancien fichier, par exemple `.env.testing.supabase`.

```
DB_CONNECTION=pgsql
DB_HOST=127.0.0.1
DB_PORT=5432
DB_DATABASE=logistique_test
DB_USERNAME=postgres
DB_PASSWORD=le_mot_de_passe_choisi_à_l_installation
DB_SSLMODE=disable
```

`.env.testing` ne doit jamais être enregistré dans Git. C'est déjà le cas : vérifiez-le avec `git status`.

## 4. Préparer la base de test

```powershell
php artisan migrate --env=testing
```

```powershell
php artisan socle:permissions --env=testing
```

```powershell
php artisan systeme:diagnostic --env=testing
```

## 5. Lancer tous les tests

```powershell
powershell -ExecutionPolicy Bypass -File scripts\diagnostic-tests.ps1
```

Le résumé est dans `storage\logs\diagnostic-<date-heure>\resume.md`.

## À savoir

- La base de test se remplit puis s'annule à chaque test : elle reste vide. Pour repartir de zéro :
  `php artisan migrate:fresh --env=testing`, puis `php artisan socle:permissions --env=testing`. **Ne lancez jamais `migrate:fresh` sans `--env=testing`** : cette commande effacerait la base Supabase.
- Après chaque nouveau lot, lancez `php artisan migrate --env=testing` en plus du `php artisan migrate` habituel.
- Pour un dernier contrôle sur Supabase avant une mise en service, remettez l'ancien `.env.testing` et lancez le diagnostic une fois.
