# TicketHub — production-style image: Apache + PHP 8.4, document root at public/.
#
# Published as ghcr.io/daemonlabsapp/tickethub (amd64 + arm64) by CI; run it
# with docker/compose.yaml. To build it yourself:
#   docker build -t tickethub .
#
# The framework itself is vendored in system/, but a small number of optional
# features (SAML sign-in) are real Composer packages, so this build stage
# runs `composer install` into vendor/ and the final stage below copies just
# that directory in — nothing else about the image needs Composer. vendor/ is
# plain PHP, so this stage runs natively on the build machine even when
# building for another architecture.
FROM --platform=$BUILDPLATFORM composer:2@sha256:5b2137f112f939a92788ceb5e55f54859d9dbf467a44037cf7760bdda949f365 AS vendor
WORKDIR /app
# Only what Composer reads, so a code change does not invalidate the cached
# package install: first the manifest and lock file (packages), then system/,
# the one directory composer.json autoloads (the optimised class map).
# --ignore-platform-reqs: the composer:2 image's own PHP is only used to run
# Composer itself here, not the app — the extensions that matter (intl,
# mbstring, ldap, …) are installed into the runtime image below.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --no-progress --no-scripts --no-autoloader --ignore-platform-reqs
COPY system/ system/
RUN composer dump-autoload --no-dev --optimize --no-scripts --ignore-platform-reqs

FROM php:8.4-apache@sha256:95c1a1dfaaffef4bcfee563838c50620457a3c00196c4bf5ddb66934d707fea2

# PHP extensions TicketHub uses. The -dev packages are only needed to compile
# them; afterwards every runtime library the compiled extensions link against
# is marked "manual" before the purge (the pattern the official php images
# use). Purging the -dev packages alone also auto-removed libicu, libzip,
# libldap… and left intl, gd, ldap and zip unable to load.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libicu-dev \
        libonig-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libwebp-dev \
        libldap2-dev \
        libzip-dev \
        ; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-configure ldap --with-libdir=lib/$(uname -m)-linux-gnu/; \
    docker-php-ext-install -j"$(nproc)" intl mbstring mysqli gd ldap zip opcache; \
    apt-mark auto '.*' > /dev/null; \
    [ -z "$savedAptMark" ] || apt-mark manual $savedAptMark > /dev/null; \
    find /usr/local/lib/php/extensions -type f -name '*.so' -exec ldd '{}' ';' \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    apt-get install -y --no-install-recommends default-mysql-client unzip; \
    rm -rf /var/lib/apt/lists/*; \
    # Fail the build, not the first request, if an extension cannot load.
    php -r 'foreach (["intl", "mbstring", "mysqli", "gd", "ldap", "zip", "curl", "openssl", "Zend OPcache"] as $e) { if (! extension_loaded($e)) { fwrite(STDERR, "missing PHP extension: $e\n"); exit(1); } } echo "extensions ok\n";'

# Production php.ini plus opcache tuned for a long-running web process.
RUN set -eux; \
    mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"; \
    { \
        echo 'opcache.enable=1'; \
        echo 'opcache.memory_consumption=128'; \
        echo 'opcache.interned_strings_buffer=16'; \
        echo 'opcache.max_accelerated_files=10000'; \
        echo 'opcache.validate_timestamps=0'; \
        echo 'upload_max_filesize=25M'; \
        echo 'post_max_size=26M'; \
        echo 'memory_limit=256M'; \
        echo 'expose_php=Off'; \
    } > "$PHP_INI_DIR/conf.d/tickethub.ini"

# Apache: serve public/ only, allow .htaccess rewrites. X-Forwarded-* from the
# bundled Caddy is honoured by the app itself (app.proxyIPs), not by Apache.
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public
RUN set -eux; \
    a2enmod rewrite headers remoteip; \
    sed -ri -e 's!/var/www/html!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/sites-available/*.conf; \
    sed -ri -e 's!/var/www/!${APACHE_DOCUMENT_ROOT}!g' /etc/apache2/apache2.conf /etc/apache2/conf-available/*.conf; \
    sed -ri -e 's!AllowOverride None!AllowOverride All!g' /etc/apache2/apache2.conf; \
    # zz- so it loads after Debian's security.conf, which sets ServerTokens OS
    # and ServerSignature On and would otherwise win: Apache's own error pages
    # would then name its version and the container's address.
    printf 'ServerTokens Prod\nServerSignature Off\n' > /etc/apache2/conf-available/zz-hardening.conf; \
    a2enconf zz-hardening

WORKDIR /var/www/html

# Tells the app it is running in this image: Admin → Address & HTTPS and
# `spark tickethub:url` then point at the Docker .env instead of .env.
ENV TICKETHUB_DOCKER=1

# Application code (see .dockerignore for what stays out) plus the vendor/
# directory built in the composer stage above. Owned by root on purpose: the
# PHP user can read the code but not rewrite it, so a file-write bug cannot
# become code execution. Only writable/ below belongs to www-data.
COPY . /var/www/html
COPY --from=vendor /app/vendor /var/www/html/vendor

# Runtime directories must be writable by the PHP user; .env is generated by the
# entrypoint on every start when it is not mounted in. The scripts are normalised
# to LF in case the build context came from a Windows checkout.
#
# The base image leaves /var/www/html world-writable with the sticky bit (1777).
# That let the PHP user create files next to the code, and the kernel's symlink
# protection (fs.protected_symlinks) then refused to let Apache follow the
# root-owned .env -> writable/.env link, so the web app silently ran without
# its .env (no address, no database settings). Root-owned 755, like the code.
RUN set -eux; \
    chown root:root /var/www/html; \
    chmod 755 /var/www/html; \
    mkdir -p writable/cache writable/logs writable/session writable/uploads writable/debugbar; \
    chown -R www-data:www-data writable; \
    # The generated .env's home (the app_config volume, which takes this
    # ownership when first created): PHP may read it, never write in it.
    install -d -o root -g www-data -m 750 /etc/tickethub; \
    chmod -R ug+rwX writable; \
    sed -i 's/\r$//' docker/entrypoint.sh docker/cron.sh; \
    chmod +x docker/entrypoint.sh docker/cron.sh

ENTRYPOINT ["/var/www/html/docker/entrypoint.sh"]
CMD ["apache2-foreground"]

EXPOSE 80
HEALTHCHECK --interval=30s --timeout=5s --start-period=60s --retries=3 \
    CMD curl -fsS http://localhost/login >/dev/null || exit 1
