#!/usr/bin/env bash
# Create .env (from .env.example) and deployment/local-credentials.env with
# freshly generated random secrets. Refuses to overwrite existing files unless
# --force is given. Prints NO secret values.
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ENV_FILE="$ROOT/.env"
CRED_FILE="$ROOT/deployment/local-credentials.env"
FORCE=0
[ "${1:-}" = "--force" ] && FORCE=1

if { [ -e "$ENV_FILE" ] || [ -e "$CRED_FILE" ]; } && [ "$FORCE" -ne 1 ]; then
  echo "[skip] .env and/or deployment/local-credentials.env already exist (use --force to regenerate;" >&2
  echo "       NOTE: regenerating changes DB/admin passwords and breaks an already-initialised stack)." >&2
  exit 0
fi

# 24 random bytes -> 48 hex chars: shell-, YAML- and URL-safe (no quoting issues).
rnd() { od -An -N24 -tx1 /dev/urandom | tr -d ' \n'; }

cp "$ROOT/.env.example" "$ENV_FILE"
for key in MARIADB_ROOT_PASSWORD DB_MYSQL_PASSWORD MH_TEST_DB_PASSWORD SYSTEM_ADMIN_PASSWORD MH_PAYSIM_SECRET; do
  value="$(rnd)"
  # '|' as sed delimiter; values are hex so no escaping is needed.
  sed -i "s|^${key}=.*|${key}=${value}|" "$ENV_FILE"
done
# A DEVELOPMENT stack runs the payment simulator and the playback probe (local end-to-end runs and the
# acceptance suite); .env.example keeps both OFF so a production .env never enables them by accident.
sed -i 's|^MH_DEV_PAYMENT_SIMULATOR=.*|MH_DEV_PAYMENT_SIMULATOR=1|; s|^MH_DEV_PLAYBACK_PROBE=.*|MH_DEV_PLAYBACK_PROBE=1|' "$ENV_FILE"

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
chmod 600 "$ENV_FILE" "$CRED_FILE" 2>/dev/null || true

echo "[ok] wrote .env and deployment/local-credentials.env (random secrets; not displayed)."
