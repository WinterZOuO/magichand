# syntax=docker/dockerfile:1
#
# MagicHand Streamer image = the OFFICIAL AVideo image + the pinned source tree.
#
#   magichand/avideo-streamer-base:<tag>   built UNMODIFIED from the official
#       WWBN/AVideo Dockerfile at the pinned tag (Ubuntu + Apache + PHP + FFmpeg
#       + cron + certbot ...). See deployment/scripts/build-images.sh.
#   this file                              adds, on top:
#       * the AVideo source tree for the pinned commit (git archive; the
#         official compose bind-mounts a checkout instead)
#       * a pinned, Encoder-less entrypoint (the official entrypoint git-clones
#         the Encoder master branch at runtime and runs it inside this container)
#       * Apache reverse proxy for the separate Encoder service, lean MPM/PHP
#         settings for a small VM
#
# No AVideo source file is modified.
ARG BASE_IMAGE=magichand/avideo-streamer-base:v29.10.0
FROM ${BASE_IMAGE}

ARG AVIDEO_REF=unknown
ARG AVIDEO_COMMIT=unknown
LABEL org.magichand.avideo.ref="${AVIDEO_REF}" \
      org.magichand.avideo.commit="${AVIDEO_COMMIT}" \
      org.magichand.role="streamer"

# 1) Application code: exact `git archive` of the pinned tag (LF endings, no .git).
#    --chown applies ownership while extracting (a later `chown -R` would copy up every
#    file into a new layer: very slow and doubles the image size).
ADD --chown=www-data:www-data avideo-src.tar /var/www/html/AVideo/

# 2) Writable runtime data lives ONLY in videos/ (named volume in compose).
#    The 213 MB User_Location IP database (install.zip) is intentionally NOT
#    extracted: it is not needed by MagicHand and the plugin tolerates its
#    absence (User_Location::isTableInstalled()).
RUN install -d -o www-data -g www-data -m 0755 /var/www/html/AVideo/videos \
 && install -d -m 0755 /etc/magichand/apache /usr/local/share/magichand

# 3) Apache: reverse proxy for the Encoder + header handling.
RUN a2enmod proxy proxy_http headers rewrite ssl xsendfile >/dev/null

# 4) PHP: small-VM limits (the official image allows 512M per request / 10G uploads).
RUN PHPV="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')" \
 && printf '%s\n' \
      '; MagicHand overrides' \
      'memory_limit = 256M' \
      'upload_max_filesize = 2G' \
      'post_max_size = 2G' \
      'max_execution_time = 7200' \
      'expose_php = Off' \
    > "/etc/php/${PHPV}/apache2/conf.d/99-magichand.ini" \
 && printf '%s\n' '; MagicHand overrides (CLI/cron)' 'memory_limit = 512M' \
    > "/etc/php/${PHPV}/cli/conf.d/99-magichand.ini"

COPY apache/vhost.conf.tmpl /etc/magichand/apache/vhost.conf.tmpl
COPY apache/app-common.conf.tmpl /etc/magichand/apache/app-common.conf.tmpl
COPY crontab /etc/magichand/crontab
COPY scripts/set-encoder-url.php /usr/local/share/magichand/set-encoder-url.php
COPY docker-entrypoint.sh /usr/local/bin/magichand-entrypoint
RUN chmod 0755 /usr/local/bin/magichand-entrypoint

# Release facts for the admin status page (placed last: cheap layer on a rebuild).
# AVideo has no release constant; configurations.version is the DB schema version.
ENV MAGICHAND_AVIDEO_REF="${AVIDEO_REF}" \
    MAGICHAND_AVIDEO_COMMIT="${AVIDEO_COMMIT}"

WORKDIR /var/www/html/AVideo/
ENTRYPOINT ["/usr/local/bin/magichand-entrypoint"]
