# API sur Vercel (phase de test)

Région **dub1 (Dublin)**, à côté de la base Supabase (eu-west-1) : les requêtes SQL ne traversent plus l'Afrique.

## Variables d'environnement (Vercel → Project → Settings → Environment Variables)

| Variable | Valeur |
|---|---|
| APP_KEY | `php artisan key:generate --show` (une clé NOUVELLE, différente du poste de développement) |
| APP_URL | adresse de l'API sur Vercel |
| DB_CONNECTION | pgsql |
| DB_HOST | aws-0-eu-west-1.pooler.supabase.com |
| DB_PORT | 6543 (pooler en mode transaction, conseillé pour Vercel) |
| DB_DATABASE / DB_USERNAME / DB_PASSWORD | comme le .env (mot de passe : le NOUVEAU après rotation) |
| DB_SSLMODE | require |
| DB_EMULER_PREPARATIONS | true (obligatoire avec le port 6543) |
| FICHIERS_DISQUE | s3 |
| AWS_ACCESS_KEY_ID / AWS_SECRET_ACCESS_KEY | Supabase → Project Settings → Storage → S3 access keys |
| AWS_DEFAULT_REGION | eu-west-1 |
| AWS_BUCKET | pieces-jointes (compartiment PRIVÉ créé dans Supabase → Storage) |
| AWS_ENDPOINT | https://VOTRE_PROJET.supabase.co/storage/v1/s3 |
| AWS_USE_PATH_STYLE_ENDPOINT | true |
| CRON_SECRET | une longue phrase aléatoire (Vercel l'envoie aux tâches planifiées) |
| SOCLE_MEMOIRE_SECONDES | 30 |

Paquet nécessaire pour le stockage S3 (une fois, sur le poste) : `composer require league/flysystem-aws-s3-v3`

## Ce qui change par rapport au VPS

- Pièces jointes sur Supabase Storage (le disque de Vercel s'efface).
- Tâches : alertes chaque matin à 6 h 30 (heure de Brazzaville) et purge le dimanche, par Vercel Cron. Les courriels toutes les
  5 minutes demandent l'offre Vercel Pro (l'offre gratuite limite les tâches à une par jour).
- Calcul de nuit M10 (Python) : il tourne sur le poste (planificateur de tâches Windows), pas sur Vercel.
- Migrations : toujours depuis le poste (`php artisan migrate`), jamais au démarrage.
- La mémoire des droits et les compteurs de tentatives sont propres à chaque instance (au plus 30 s de décalage après un
  changement de droits).
