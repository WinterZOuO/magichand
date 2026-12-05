#!/usr/bin/env bash
# Apply (or check) the MagicHand look that lives in AVideo's OWN settings. Idempotent: run it as often as you like.
#
#   bash deployment/scripts/apply-branding.sh           # apply: write what differs, print every item
#   bash deployment/scripts/apply-branding.sh check     # write nothing; exit 1 if the stack is not in the planned state
#
# What it manages (plugin/MagicBusiness/Services/Branding.php is the single list, docs/frontend/THEME.md explains each item):
#   files   videos/userPhoto/logo.png, videos/favicon.png, videos/favicon.ico   (copied from plugin/MagicBusiness/assets/brand/)
#   config  configurations.webSiteTitle / logo / description
#   options CustomizeAdvanced, Gallery (home page), MobileManager (web app colours)
# The stylesheet and the footer need no setting: MagicBusiness serves them through AVideo's plugin hooks.
#
# When to run it: on a FRESH stack (after the installer and after MagicBusiness is enabled, see docs/phase-0/DEPLOYMENT.md),
# after an AVideo upgrade (an upgrade may reset options or the stock favicon), and after changing a file in
# plugin/MagicBusiness/assets/brand/. It does not touch AVideo's code, only the rows and files the admin screens write.
set -Eeuo pipefail
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'   # Git Bash on Windows must not rewrite container paths
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"

MODE="${1:-apply}"
case "$MODE" in apply | check) ;; *) echo "usage: bash deployment/scripts/apply-branding.sh [apply|check]" >&2; exit 2 ;; esac

[ -n "$(docker compose ps -q streamer 2>/dev/null)" ] || { echo "the stack is not running: docker compose up -d" >&2; exit 2; }

# As the web server user, so the files written under videos/ belong to Apache like the ones AVideo itself writes.
exec docker compose exec -T -u www-data streamer php plugin/MagicBusiness/install/branding.php "$MODE"
