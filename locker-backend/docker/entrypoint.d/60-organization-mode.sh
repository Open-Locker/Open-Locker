#!/bin/bash
#
# Stop the container when more than one organization exists and
# multi-organization mode is off (ADR-0067 decision 21).
#
# PHP-FPM starts the application again for each request, so the web server has
# no start of its own that could do this check. The workers check it when their
# artisan command starts. The number 60 puts this script after the migrations
# and the config cache of the base image (50-laravel-automations.sh).
#
# The base image sets SERVERSIDEUP_DEFAULT_COMMAND=true only when the container
# starts the web server. Other commands, such as
# `docker compose run --rm app php artisan config:clear`, must stay available.

set -e

if [ "$SERVERSIDEUP_DEFAULT_COMMAND" != "true" ]; then
    exit 0
fi

php /var/www/html/artisan organizations:check-mode
