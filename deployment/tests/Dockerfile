# syntax=docker/dockerfile:1
#
# Test-runner image = the MagicHand Streamer image + a COMPLETE, locked PHPUnit.
#
# AVideo's own vendor/phpunit is unusable: its .gitignore contains the pattern `test.*`, which on
# case-insensitive checkouts removed PHPUnit's src/Framework/Test.php from the repository, so
# `vendor/bin/phpunit` dies with: Interface "PHPUnit\Framework\Test" not found.
# PHPUnit is therefore installed from deployment/tests/composer.lock (with AVideo's own bundled
# composer.phar; packages come from packagist.org at build time) into /opt/phpunit, never into the
# AVideo tree and never into the runtime Streamer image.
ARG BASE_IMAGE=magichand/avideo-streamer:v29.10.0
FROM ${BASE_IMAGE}
LABEL org.magichand.role="tests"
COPY composer.json composer.lock /opt/phpunit/
RUN cd /opt/phpunit \
 && COMPOSER_ALLOW_SUPERUSER=1 php /var/www/html/AVideo/composer.phar install \
      --no-interaction --no-progress --no-scripts --prefer-dist \
 && php /opt/phpunit/vendor/bin/phpunit --version
