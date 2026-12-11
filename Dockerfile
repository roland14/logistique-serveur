# API Logistique sur Render (service Docker gratuit, Francfort) : FrankenPHP + PHP 8.4.
# Le disque du conteneur n'est pas durable : pièces jointes sur Supabase Storage (FICHIERS_DISQUE=s3),
# journaux vers stderr, pas de cache de configuration (les variables d'environnement sont lues à l'exécution).
FROM dunglas/frankenphp:1-php8.4-bookworm

RUN install-php-extensions pdo_pgsql pgsql intl zip bcmath opcache

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app

# Dépendances d'abord (couche réutilisée tant que composer.lock ne change pas)
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --no-progress

COPY . .
RUN composer dump-autoload --optimize --no-dev --no-interaction \
 && mkdir -p storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs storage/app bootstrap/cache \
 && rm -f bootstrap/cache/config.php bootstrap/cache/routes-v7.php \
 && php artisan package:discover --ansi \
 && mkdir -p /data/caddy /config/caddy \
 && chown -R www-data:www-data storage bootstrap/cache /data/caddy /config/caddy

COPY Caddyfile /etc/frankenphp/Caddyfile

ENV PORT=8080 \
    APP_ENV=production \
    APP_DEBUG=false \
    LOG_CHANNEL=stderr \
    CACHE_STORE=file \
    SESSION_DRIVER=array \
    QUEUE_CONNECTION=sync \
    DB_PERSISTANT=false \
    PROXIES_DE_CONFIANCE=*

# L'image officielle donne au binaire le droit d'écouter les ports < 1024 (capacité « setcap »). Render interdit ces
# capacités aux processus non administrateurs (« exec: frankenphp: Operation not permitted ») : on l'enlève,
# inutile ici puisque le service écoute sur 8080.
RUN apt-get update && apt-get install -y --no-install-recommends libcap2-bin \
 && (setcap -r /usr/local/bin/frankenphp || true) \
 && apt-get purge -y libcap2-bin && apt-get autoremove -y && rm -rf /var/lib/apt/lists/*

USER www-data

CMD ["frankenphp", "run", "--config", "/etc/frankenphp/Caddyfile"]
