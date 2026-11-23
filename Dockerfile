FROM trafex/php-nginx:latest

# Switch to root to install packages
USER root

# Install PostgreSQL extensions and build tools for the PHP 8.5 runtime.
RUN apk upgrade --no-cache \
    && apk add --no-cache \
    php85-pdo_pgsql \
    php85-pgsql \
    composer \
    nodejs \
    npm

# Fail closed if the repositories do not yet provide the security releases.
RUN php -r 'exit(version_compare(PHP_VERSION, "8.5.13", ">=") ? 0 : 1);' \
    && php85 -r 'exit(version_compare(PHP_VERSION, "8.5.13", ">=") ? 0 : 1);' \
    && nginx_version="$(nginx -v 2>&1 | sed 's#^nginx version: nginx/##')" \
    && php -r 'exit(version_compare($argv[1], "1.30.7", ">=") ? 0 : 1);' "$nginx_version"

# Set working directory
WORKDIR /var/www/html

# Copy application files
COPY --chown=nobody:nobody . .

# Copy nginx config
COPY projecthub-nginx.conf /etc/nginx/conf.d/default.conf

# Install PHP dependencies
RUN composer install --no-dev --optimize-autoloader --no-interaction

# Build frontend assets
RUN npm install && npm run build && rm -rf node_modules

# Create storage structure, storage symlink, and set permissions
RUN mkdir -p storage/logs storage/framework/cache storage/framework/sessions \
    storage/framework/views storage/app/public bootstrap/cache \
    && php artisan storage:link \
    && chown -R nobody:nobody storage bootstrap/cache \
    && chmod -R 775 storage bootstrap/cache

# Cache config, routes, and views for production
RUN php artisan optimize

# The entrypoint re-caches config from the bind-mounted .env on start, so a
# credential change only needs a restart rather than a rebuild.
COPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh
RUN chmod 755 /usr/local/bin/entrypoint.sh

# Switch back to non-root user
USER nobody

EXPOSE 8080

# CMD is repeated from the base image because declaring ENTRYPOINT here resets
# the inherited CMD to null.
ENTRYPOINT ["/usr/local/bin/entrypoint.sh"]
CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
