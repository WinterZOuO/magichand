#!/usr/bin/env bash
# Create .env (from .env.example) with freshly generated random secrets. Refuses to overwrite existing
# files unless --force is given. Prints NO secret values.
#
#   bash deployment/scripts/gen-secrets.sh                # DEVELOPMENT config (the default): MH_ENV=development, payment simulator and
#                                                         # playback probe ON, plus deployment/local-credentials.env (test-account logins)
#   bash deployment/scripts/gen-secrets.sh --production   # PRODUCTION config: MH_ENV=production, both development flags 0, no simulator
#                                                         # secret, no test-account file
#   add --force to regenerate over an existing .env (this CHANGES the DB/admin passwords and breaks an already-initialised stack)
#
# MH_ENV is what keeps the development-only features out of production: the payment simulator and the playback probe run
# only with MH_ENV=development AND their own flag set to 1 (plugin/MagicBusiness/Services/Environment.php).
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/.env"
CRED_FILE="$ROOT/deployment/local-credentials.env"
FORCE=0
MODE=development
for arg in "$@"; do
  case "$arg" in
    --force) FORCE=1 ;;
    --production) MODE=production ;;
    --development) MODE=development ;;
    *) echo "usage: gen-secrets.sh [--production | --development] [--force]" >&2; exit 2 ;;
  esac
done

if [ "$MODE" = production ]; then existing=("$ENV_FILE"); else existing=("$ENV_FILE" "$CRED_FILE"); fi
for f in "${existing[@]}"; do
  if [ -e "$f" ] && [ "$FORCE" -ne 1 ]; then
    echo "[skip] ${f#"$ROOT"/} already exists (use --force to regenerate;" >&2
    echo "       NOTE: regenerating changes DB/admin passwords and breaks an already-initialised stack)." >&2
    exit 0
  fi
done

# 24 random bytes -> 48 hex chars: shell-, YAML- and URL-safe (no quoting issues).
rnd() { od -An -N24 -tx1 /dev/urandom | tr -d ' \n'; }

# set_var KEY VALUE: replace the KEY= line of .env (appended if the template lacks it). Values are hex or fixed words,
# so '|' as the sed delimiter needs no escaping.
set_var() {
  if grep -q "^$1=" "$ENV_FILE"; then
    sed -i "s|^$1=.*|$1=$2|" "$ENV_FILE"
  else
    [ -z "$(tail -c1 "$ENV_FILE")" ] || printf '\n' >> "$ENV_FILE"
    printf '%s=%s\n' "$1" "$2" >> "$ENV_FILE"
  fi
}

# tr: a Windows checkout may hold .env.example with CRLF line ends; a CR inside a value breaks `source .env` in the scripts.
tr -d '\r' < "$ROOT/.env.example" > "$ENV_FILE"
for key in MARIADB_ROOT_PASSWORD DB_MYSQL_PASSWORD MH_TEST_DB_PASSWORD SYSTEM_ADMIN_PASSWORD; do
  set_var "$key" "$(rnd)"
done

if [ "$MODE" = production ]; then
  # PRODUCTION: the development-only features are off, and the code refuses them anyway without MH_ENV=development.
  # No simulator secret (it must not exist outside development) and no test accounts.
  set_var MH_ENV production
  set_var MH_DEV_PAYMENT_SIMULATOR 0
  set_var MH_DEV_PLAYBACK_PROBE 0
  set_var MH_PAYSIM_SECRET ""
else
  # DEVELOPMENT: a dev-ready .env. The payment simulator and the playback probe run (local end-to-end runs and the
  # acceptance suite), which needs the explicit marker MH_ENV=development; .env.example keeps everything off/production.
  set_var MH_ENV development
  set_var MH_PAYSIM_SECRET "$(rnd)"
  set_var MH_DEV_PAYMENT_SIMULATOR 1
  set_var MH_DEV_PLAYBACK_PROBE 1

  umask 077
  cat > "$CRED_FILE" <<EOF
# Local test-account logins for the dev stack. GITIGNORED. Generated $(date -u +%Y-%m-%dT%H:%M:%SZ).
# The AVideo admin login is user "admin" with SYSTEM_ADMIN_PASSWORD from .env.
MH_TEST_MEMBER_USER=mh_member
MH_TEST_MEMBER_PASS=$(rnd)
MH_TEST_MEMBER_EMAIL=mh_member@magichand.test
MH_TEST_TUTOR_USER=mh_tutor
MH_TEST_TUTOR_PASS=$(rnd)
MH_TEST_TUTOR_EMAIL=mh_tutor@magichand.test
EOF
  chmod 600 "$CRED_FILE" 2>/dev/null || true
fi
chmod 600 "$ENV_FILE" 2>/dev/null || true

if [ "$MODE" = production ]; then
  echo "[ok] wrote .env (random secrets; not displayed)."
  echo "[PRODUCTION CONFIG] MH_ENV=production: payment simulator and playback probe are OFF (and refused by the code even if someone switches them on)."
  echo "     No test-account file was written. Next: set PUBLIC_HOST, PUBLIC_HTTPS_PORT and BIND_ADDRESS in .env, install the real certificate,"
  echo "     keep .env at mode 600 (docs/phase-0/DEPLOYMENT.md section 6)."
else
  echo "[ok] wrote .env and deployment/local-credentials.env (random secrets; not displayed)."
  echo "[DEVELOPMENT CONFIG] MH_ENV=development: the payment simulator and the playback probe are ON. This .env is for local development only:"
  echo "     never copy it to a production host. For a production .env run: bash deployment/scripts/gen-secrets.sh --production"
fi
