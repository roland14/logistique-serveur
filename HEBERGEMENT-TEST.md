# Hébergement de test (avant le VPS)

- Web : Vercel, offre gratuite (site statique, aucune variable à saisir).
- API : Render, offre gratuite, service Docker à Francfort (Dockerfile + render.yaml).
- Tâches planifiées : GitHub Actions (.github/workflows/taches.yml) appelle /v1/systeme/taches/... avec CRON_SECRET.
- Pièces jointes : Supabase Storage (FICHIERS_DISQUE=s3, paquet league/flysystem-aws-s3-v3).

Limites de l'offre gratuite Render : le service s'endort après 15 minutes sans visite et met environ une minute à se
réveiller ; le disque est effacé à chaque redémarrage (d'où Supabase Storage).

Retour au VPS : FICHIERS_DISQUE=local, cron classique (schedule:run), DB_PORT=5432, DB_EMULER_PREPARATIONS=false.
Les fichiers Dockerfile.vercel / vercel.json du lot L044 ne servent plus ; ils peuvent rester ou être supprimés.
