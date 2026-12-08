# The analysis container: every tool plus sonar-scanner. Build from the repository root.
ARG PHP_VERSION=8.4
FROM node:22-bookworm-slim AS node
FROM sonarsource/sonar-scanner-cli:11 AS sonar-scanner
FROM composer:2 AS composer

FROM php:${PHP_VERSION}-cli-bookworm

ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip curl python3 python3-venv openjdk-17-jre-headless \
    && rm -rf /var/lib/apt/lists/* \
    && install-php-extensions bcmath exif gd intl pcntl pcov pdo_mysql pdo_pgsql redis zip \
    && echo 'memory_limit=-1' > /usr/local/etc/php/conf.d/zz-memory.ini

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
    && npm install --global cspell @cspell/cspell-json-reporter
COPY --from=sonar-scanner /opt/sonar-scanner /opt/sonar-scanner

WORKDIR /opt/quality-tools
COPY composer.json ./
RUN COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-interaction --no-progress --no-plugins
COPY bin bin
COPY src src
COPY resources resources
RUN composer dump-autoload --no-plugins --optimize --no-interaction \
    && bin/quality-tools install \
    && for tool in gitleaks trivy venv/bin/semgrep zap/zap.sh; do test -x "vendor/bin-tools/$tool" || exit 1; done

# COMPOSER_NO_BLOCKING: vulnerable dependencies must install so that they can be analysed and reported.
# Appended, so a project's own vendor/bin still wins (BinaryLocator looks there first)
ENV PATH="/opt/quality-tools/bin:/opt/quality-tools/vendor/bin:/opt/quality-tools/vendor/bin-tools:/opt/quality-tools/vendor/bin-tools/venv/bin:/opt/quality-tools/vendor/bin-tools/zap:/opt/sonar-scanner/bin:${PATH}" \
    NODE_PATH=/usr/local/lib/node_modules \
    HOME=/tmp/home \
    COMPOSER_HOME=/cache/composer \
    npm_config_cache=/cache/npm \
    TRIVY_CACHE_DIR=/cache/trivy \
    SONAR_USER_HOME=/cache/sonar \
    COMPOSER_NO_BLOCKING=1

# The container runs as the caller's user id, so these must be writable by anyone
RUN git config --system safe.directory '*' \
    && mkdir -p /src /reports /workspace /cache /tmp/home \
    && chmod 1777 /reports /workspace /cache /tmp/home

ENTRYPOINT ["quality-tools"]
CMD ["ci"]
