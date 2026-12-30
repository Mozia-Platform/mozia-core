# Mozia — Production Dockerfile
# Multi-stage build for Laravel web, queue, and scheduler processes.
# Reverb is intentionally not bundled here; operate it as a separate service.

FROM composer:2.8 AS builder

WORKDIR /app

# Install system deps for composer.
#
# The composer official images are Alpine-based, so apt-get does not exist here and this
# stage exited 127 ("not found") on its first instruction -- the image could never be
# built at all. git and unzip are what --prefer-dist needs for VCS sources and archives.
RUN apk add --no-cache git unzip

COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist

COPY . .

# `composer dump-autoload` fires Laravel's post-autoload-dump script, which runs
# `artisan package:discover`. That refuses with "Please provide a valid cache path."
# unless these directories exist and are writable, so the build failed here.
RUN mkdir -p bootstrap/cache \
        storage/framework/cache/data \
        storage/framework/sessions \
        storage/framework/views \
        storage/logs \
    && chmod -R 0777 bootstrap/cache storage \
    && composer dump-autoload --optimize

# Frontend stage.
#
# Derived from the builder, not from a plain node image, because `npm run build` cannot
# run without PHP: @laravel/vite-plugin-wayfinder shells out to
# `php artisan wayfinder:generate --with-form` during the Vite build. A node-only stage
# answers "/bin/sh: php: not found" after transforming 0 modules. It also needs vendor/,
# because artisan has to boot to enumerate the routes.
#
# Node lives only in this stage. The runtime image below copies the built assets out and
# never installs a JavaScript toolchain.
FROM builder AS frontend

RUN apk add --no-cache nodejs npm

# `npm ci` installs exactly what package-lock.json pins, and fails if the lockfile and
# package.json disagree -- so the asset build is reproducible rather than "whatever npm
# resolved today".
RUN npm ci

RUN set -e; \
    npm run build; \
    if [ ! -f public/build/manifest.json ]; then \
        echo "FAIL: the Vite build produced no manifest" >&2; exit 1; \
    fi

# Production stage
# The Alpine release is pinned. The floating php:8.3-fpm-alpine tag moved to Alpine 3.25,
# which has no postgresql16-client (the backup tools below must be PostgreSQL 16) and whose
# repository rejected this build's -dev packages. Alpine 3.24 is the release the published
# images were built on (PostgreSQL client 16, mariadb-client 11.8). Moving to a newer
# Alpine release is a deliberate change: re-check the client versions below when you do.
FROM php:8.3-fpm-alpine3.24

# The -dev packages carry the headers AND pull in the shared libraries the extensions
# link against. Deleting the -dev list therefore also deleted libpq, libzip, icu-libs and
# oniguruma, because nothing else held a reference to them. The extensions compiled and
# then failed to LOAD:
#
#   PHP Warning: Unable to load dynamic library 'pdo_pgsql' ...
#   Error loading shared library libpq.so.5: No such file or directory
#
# which surfaces at the first database query, not at build time. The runtime libraries are
# installed in their own right; only the headers go into the virtual package that is
# deleted.
#
# --upgrade on the build dependencies: the -dev packages in the Alpine repository can require
# a newer revision of a base package (musl) than the php image ships, and apk then refuses
# to install them ("breaks: musl-dev-…[musl=…]"). --upgrade lets apk move that dependency to
# the revision the repository pairs with its -dev package. The chain has no `|| true`: any
# failure stops the build at this instruction.
RUN apk add --no-cache \
    nginx \
    supervisor \
    libpq \
    libzip \
    icu-libs \
    oniguruma \
    && apk add --no-cache --upgrade --virtual .build-deps \
        postgresql-dev \
        libzip-dev \
        icu-dev \
        oniguruma-dev \
    && docker-php-ext-configure pgsql -with-pgsql=/usr/local \
    && docker-php-ext-install -j$(nproc) \
        pdo_pgsql \
        pgsql \
        pdo_mysql \
        mbstring \
        zip \
        intl \
        opcache \
        pcntl \
        bcmath \
    && apk del .build-deps

# Redis extension. $PHPIZE_DEPS pulls in musl-dev too, hence --upgrade (see above).
RUN apk add --no-cache --upgrade $PHPIZE_DEPS \
    && pecl install redis \
    && docker-php-ext-enable redis \
    && apk del $PHPIZE_DEPS

# Every extension Core needs must LOAD, on each supported engine: pdo_pgsql for PostgreSQL,
# pdo_mysql for MySQL and MariaDB (Core 1.2.0). pdo_mysql uses the bundled mysqlnd driver, so
# it needs no client library. The build steps above fail on their own errors; this check
# also fails the build when an extension compiled but does not load.
RUN set -e; \
    if php -v 2>&1 | grep -qi 'unable to load'; then \
        echo "FAIL: an extension does not load" >&2; php -v >&2; exit 1; \
    fi; \
    for ext in pdo_pgsql pgsql pdo_mysql mbstring zip intl pcntl bcmath redis; do \
        if ! php -m | grep -qx "$ext"; then \
            echo "FAIL: PHP extension $ext is not loaded" >&2; exit 1; \
        fi; \
    done; \
    echo "PHP extensions load: pdo_pgsql pgsql pdo_mysql mbstring zip intl pcntl bcmath redis"

# PostgreSQL client tools for `mozia:backup`, `mozia:backup-verify` and `mozia:restore`,
# which shell out to pg_dump and pg_restore. Without them the image answered
# "pg_dump failed (exit 127): pg_dump: not found" to the documented backup command.
#
# Only the client package (pg_dump, pg_restore, psql; no server), at the major Core 1.0
# targets: PostgreSQL 16. pg_dump refuses a server NEWER than itself, so a deployment on a
# newer major needs matching client tools (MOZIA_PG_BIN_DIR). Installed after the
# extension builds so their postgresql-dev build dependency cannot move the default
# client version. The check fails the build if the tools are missing or not 16.
RUN set -e; \
    apk add --no-cache postgresql16-client; \
    for tool in pg_dump pg_restore; do \
        version="$($tool --version)"; \
        case "$version" in \
            *"(PostgreSQL) 16."*) echo "$version" ;; \
            *) echo "FAIL: $tool is not PostgreSQL 16: $version" >&2; exit 1 ;; \
        esac; \
    done

# MariaDB client tools (mariadb-dump, mariadb) for backups on MariaDB 10.11 and 11.4.
# mariadb-dump reads servers of its own series or older, so the client must be at least the
# newest supported series, 11.4; the check fails the build otherwise. mozia:restore runs the
# client with --binary-mode --sandbox (MariaDbDumpTool::RESTORE_SAFETY), so no client command
# in a dump runs; --sandbox exists from MariaDB 11.4.2 / 10.11.8, and the build fails unless
# this client lists both options.
#
# MySQL 8.4 is different. Alpine ships no Oracle client, Oracle's Linux binaries need glibc
# (this image is musl), and mariadb-dump is not a supported client for MySQL 8.4. By the
# owner's decision on Q7, MySQL 8.4 backups run with the official Oracle client on a host
# (MOZIA_MYSQL_BIN_DIR) or in a sidecar (mozia:backup --database-dump; BACKUP_RESTORE.md), and
# inside this image mozia:backup refuses. The package also installs MariaDB binaries under
# MySQL names (mysql, mysqldump, ...): every /usr/bin/mysql* that is MariaDB's is removed, so
# nothing in the image can pick a MariaDB binary for a MySQL server by name.
RUN set -e; \
    apk add --no-cache mariadb-client; \
    version="$(mariadb-dump --version)"; \
    echo "$version"; \
    series="$(echo "$version" | sed -n 's/.*[^0-9]\([0-9][0-9]*\)\.\([0-9][0-9]*\)\.[0-9][0-9]*-MariaDB.*/\1 \2/p')"; \
    major="${series% *}"; minor="${series#* }"; \
    if [ -z "$series" ] || [ "$major" -lt 11 ] || { [ "$major" -eq 11 ] && [ "$minor" -lt 4 ]; }; then \
        echo "FAIL: mariadb-dump is not MariaDB 11.4 or newer: $version" >&2; exit 1; \
    fi; \
    client="$(mariadb --version)"; echo "$client"; \
    for option in --binary-mode --sandbox; do \
        if ! mariadb --help 2>/dev/null | grep -qE -- "(^|[^-[:alnum:]])${option}([^-[:alnum:]]|$)"; then \
            echo "FAIL: the mariadb client has no ${option} option (needs MariaDB 11.4.2 or newer): $client" >&2; exit 1; \
        fi; \
    done; \
    for path in /usr/bin/mysql*; do \
        [ -e "$path" ] || [ -L "$path" ] || continue; \
        case "$(readlink -f "$path" 2>/dev/null)" in \
            *mariadb*) mariadb_name=yes ;; \
            *) if "$path" --version </dev/null 2>&1 | grep -q MariaDB; then mariadb_name=yes; else mariadb_name=no; fi ;; \
        esac; \
        if [ "$mariadb_name" = yes ]; then \
            rm -f "$path"; echo "removed $path: a MariaDB binary under a MySQL name"; \
        fi; \
    done; \
    for tool in mysqldump mysql; do \
        if command -v "$tool" >/dev/null 2>&1; then \
            echo "FAIL: $tool is still on PATH: $("$tool" --version 2>&1)" >&2; exit 1; \
        fi; \
    done

# PHP config
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"
COPY docker/php.ini /usr/local/etc/php/conf.d/99-mozia.ini

# Nginx config
COPY docker/nginx.conf /etc/nginx/http.d/default.conf

# Supervisor
COPY docker/supervisor.conf /etc/supervisor/conf.d/supervisord.conf

WORKDIR /var/www/html

COPY --from=builder /app /var/www/html

# Only the compiled assets cross over: no node_modules, no npm, no Node runtime.
COPY --from=frontend /app/public/build /var/www/html/public/build

# A dashboard that cannot render is not a working image. Fail the build here rather than
# serving "Vite manifest not found" to the first person who opens a page.
# Written with explicit `if`/`exit`, not `cmd || (echo; exit 1)`. In a chain the latter
# happens to propagate, but inside a loop `exit` leaves only the subshell and the check
# silently passes -- a mistake already found once in this repository's tooling.
RUN set -e; \
    if [ ! -f /var/www/html/public/build/manifest.json ]; then \
        echo "FAIL: the Vite manifest is missing from the runtime image" >&2; exit 1; \
    fi; \
    if command -v node >/dev/null 2>&1; then \
        echo "FAIL: Node leaked into the production runtime" >&2; exit 1; \
    fi; \
    if command -v npm >/dev/null 2>&1; then \
        echo "FAIL: npm leaked into the production runtime" >&2; exit 1; \
    fi; \
    echo "runtime image carries built assets and no JavaScript toolchain"

# Nothing from the build host's working tree beyond the source may reach the image: no
# dotenv files, keys, registry credentials, dumps or backups, no node_modules at any depth,
# no storage/ contents, no framework caches, no docs or tests. .dockerignore keeps these out
# of the build context; this re-checks the FINAL tree, so a .dockerignore regression fails
# the build instead of shipping a developer's .env or bootstrap/cache/config.php.
# vendor/ is installed inside the builder by composer, not copied from the host, so it is
# skipped for the file patterns (a dependency may legitimately ship a CA bundle) but still
# checked for node_modules. bootstrap/cache may only hold what `package:discover` and the
# modules package write during the build.
RUN set -e; \
    cd /var/www/html; \
    leaked="$( \
        find . -path ./vendor -prune -o \( \
            -name .git -o -name node_modules -o -name .claude \
            -o -name .env -o -name '.env.*' -o -name .envrc \
            -o -name '*.pem' -o -name '*.key' -o -name '*.p12' -o -name '*.pfx' \
            -o -name '*.jks' -o -name '*.keystore' \
            -o -name 'id_rsa*' -o -name 'id_dsa*' -o -name 'id_ecdsa*' -o -name 'id_ed25519*' \
            -o -name auth.json -o -name .pgpass -o -name .netrc \
            -o -name .npmrc -o -name .yarnrc -o -name .yarnrc.yml \
            -o -name 'mozia-backup-*' -o -name '*.dump' -o -name '*.sql' -o -name '*.sql.gz' \
            -o -name '*.tar.gz' -o -name '*.tgz' \
            -o -name 'MOZIA_*.md' -o -name '*_RESULT*.md' \
        \) -print; \
        find vendor -name node_modules -prune -print; \
        find storage -type f ! -name .gitignore -print; \
        find bootstrap/cache -type f ! -name .gitignore ! -name packages.php \
            ! -name services.php ! -name modules.php -print; \
        for path in docs docs-site tests test-results playwright-report blob-report coverage \
                .phpunit.cache storage/e2e storage/backups bootstrap/ssr public/hot public/storage; do \
            if [ -e "$path" ] || [ -L "$path" ]; then echo "./$path"; fi; \
        done \
    )"; \
    if [ -n "$leaked" ]; then \
        echo "FAIL: build-host files leaked into the production runtime:" >&2; \
        echo "$leaked" >&2; \
        exit 1; \
    fi; \
    echo "runtime image carries no build-host secrets, state, dependencies, docs or tests"

# Permissions are normalized rather than inherited from the build context. A checkout made
# under umask 077 has 0600 files and 0700 directories; copied as-is, php-fpm (www-data, the
# owner) still ran, but nginx (user `nginx`) could not traverse public/ and every /build
# asset answered 404. `go+rX,go-w` gives the modes of a umask 022 checkout (0600 -> 0644,
# 0700 -> 0755): readable, directories traversable, the owner's bits untouched so
# executables stay executable, nothing group- or world-writable. (Not `u=rwX`: BusyBox
# chmod evaluates X after clearing the owner's bits and drops the execute bit.)
# Ownership and the storage/ and bootstrap/cache modes are unchanged.
RUN chown -R www-data:www-data /var/www/html \
    && chmod -R go+rX,go-w /var/www/html \
    && chmod -R 755 /var/www/html/storage /var/www/html/bootstrap/cache

EXPOSE 80

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisor/conf.d/supervisord.conf"]
