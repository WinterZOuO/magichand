# syntax=docker/dockerfile:1
#
# MagicHand Encoder image = the OFFICIAL AVideo-Encoder image + the PHP pcntl extension.
#
#   magichand/avideo-encoder-base:<tag>  built UNMODIFIED from the official WWBN/AVideo-Encoder
#                                         Dockerfile (php:8.2-apache + FFmpeg 7.1 from Debian trixie).
#
# Why pcntl? The official image is built without it. Without pcntl, Encoder::exec()
# (objects/Encoder.php) falls back to  exec(replaceFFMPEG($cmd))  which re-adds
# `-user_agent "..."` to EVERY FFmpeg command, and FFmpeg rejects that input option for local
# files ("Option user_agent not found" / exit 8): every encode of an uploaded file fails.
# With pcntl the Encoder forks a worker and runs the already sanitised command, i.e. the code
# path it was designed for (it also records worker PIDs for its monitor).
# Verified on v8.7.0: encode fails without this layer, succeeds with it (see ACCEPTANCE-REPORT).
ARG BASE_IMAGE=magichand/avideo-encoder-base:v8.7.0
FROM ${BASE_IMAGE}

ARG ENCODER_REF=unknown
ARG ENCODER_COMMIT=unknown
LABEL org.magichand.encoder.ref="${ENCODER_REF}" \
      org.magichand.encoder.commit="${ENCODER_COMMIT}" \
      org.magichand.role="encoder"

RUN docker-php-ext-install -j2 pcntl \
 && docker-php-source delete \
 && php -r 'if (!function_exists("pcntl_fork")) { fwrite(STDERR, "pcntl missing\n"); exit(1); }'
