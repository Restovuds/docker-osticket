# osTicket on the official PHP-FPM image, served by nginx in the same container.
# Generic: nothing in this image is specific to one installation. The configuration file and any
# local additions are mounted at run time (see README.md).

ARG PHP_VERSION=8.4.28
ARG DEBIAN_RELEASE=bookworm

FROM debian:${DEBIAN_RELEASE}-slim AS source

ARG OSTICKET_VERSION=1.18.4
ARG OSTICKET_SHA256=a4187df5f52dd41625e6b61b322245853542e12b5969a45f0a6d81f7ab8151a7

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends ca-certificates curl patch unzip; \
    curl -fsSL -o /tmp/osticket.zip \
        "https://github.com/osTicket/osTicket/releases/download/v${OSTICKET_VERSION}/osTicket-v${OSTICKET_VERSION}.zip"; \
    echo "${OSTICKET_SHA256}  /tmp/osticket.zip" | sha256sum -c -; \
    unzip -q /tmp/osticket.zip -d /tmp/osticket; \
    mv /tmp/osticket/upload /osticket; \
    # The installer is only needed for a new installation; the entrypoint puts it back then.
    mv /osticket/setup /osticket-setup

# Fixes for bugs in the osTicket release itself. A patch that no longer applies stops the build.
COPY patches/ /patches/
RUN set -eux; \
    for file in /patches/*.patch; do patch -d /osticket -p1 --fuzz=0 < "$file"; done

FROM php:${PHP_VERSION}-fpm-${DEBIAN_RELEASE}

ARG OSTICKET_VERSION=1.18.4
ARG APCU_VERSION=5.1.24

LABEL org.opencontainers.image.title="osTicket" \
      org.opencontainers.image.description="osTicket on PHP-FPM and nginx" \
      org.opencontainers.image.version="${OSTICKET_VERSION}" \
      org.opencontainers.image.source="https://github.com/Restovuds/docker-osticket" \
      org.opencontainers.image.licenses="GPL-2.0-only"

# PHP extensions osTicket asks for (mysqli is required; gd, intl, zip, apcu and opcache are
# recommended). ctype, iconv, xml, dom, json, mbstring, phar and fileinfo ship with the base image.
# Build dependencies are removed again, keeping only the libraries the extensions link against.
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        libfreetype6-dev \
        libicu-dev \
        libjpeg62-turbo-dev \
        libpng-dev \
        libzip-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" gd intl mysqli opcache zip; \
    pecl install "apcu-${APCU_VERSION}"; \
    docker-php-ext-enable apcu; \
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark; \
    extDir="$(php -r 'echo ini_get("extension_dir");')"; \
    ldd "$extDir"/*.so \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u \
        | xargs -r dpkg-query --search \
        | cut -d: -f1 \
        | sort -u \
        | xargs -rt apt-mark manual; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    rm -rf /var/lib/apt/lists/* /tmp/pear

RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends msmtp nginx tini; \
    rm -rf /var/lib/apt/lists/*; \
    rm -f /etc/nginx/sites-enabled/default; \
    ln -sf /dev/stdout /var/log/nginx/access.log; \
    ln -sf /dev/stderr /var/log/nginx/error.log; \
    mkdir -p /var/log/osticket; \
    chown www-data:www-data /var/log/osticket; \
    command -v runuser; \
    cp "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

COPY --from=source /osticket /var/www/osticket
COPY --from=source /osticket-setup /usr/src/osticket-setup
COPY rootfs/ /

RUN set -eux; \
    chown -R root:root /var/www/osticket; \
    chmod +x /usr/local/bin/osticket-entrypoint

WORKDIR /var/www/osticket

EXPOSE 80

ENTRYPOINT ["tini", "-g", "--", "osticket-entrypoint"]
