# Development image for the DFP Factory.
#
# PHP 8.5 is chosen to match composer.lock: laravel/framework requires ^8.3,
# but the locked Symfony 8 components require PHP >= 8.4.1, so 8.3 cannot
# install the lockfile. The base image already ships Composer, Git and PHP's
# sqlite3 / pdo_sqlite extensions; the only addition is the sqlite3 command
# line client, for inspecting the local development database.
ARG PHP_IMAGE=mcr.microsoft.com/devcontainers/php:4-8.5-bookworm
FROM ${PHP_IMAGE}

RUN apt-get update \
    && apt-get install -y --no-install-recommends sqlite3 \
    && apt-get clean \
    && rm -rf /var/lib/apt/lists/*
