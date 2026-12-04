#!/usr/bin/env bash
# Convert CRLF -> LF for every text file of the workspace that is executed or parsed
# inside a Linux container (see .gitattributes). Idempotent. Skips vendor-src/, binaries
# and generated folders. Run it after editing files on Windows.
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
changed=0
while IFS= read -r -d '' f; do
  if grep -qP '\r' "$f" 2>/dev/null; then
    sed -i 's/\r$//' "$f"
    echo "[eol] fixed $f"
    changed=$((changed+1))
  fi
done < <(find . \
  \( -path ./vendor-src -o -path ./.git -o -path ./deployment/certs -o -path ./deployment/build-logs -o -path ./deployment/backups -o -path ./deployment/build -o -path '*/node_modules' -o -path '*/vendor' \) -prune -o \
  -type f \( -name '*.sh' -o -name '*.php' -o -name '*.sql' -o -name '*.conf' -o -name '*.ini' -o -name '*.cnf' -o -name '*.tmpl' \
             -o -name '*.yml' -o -name '*.yaml' -o -name '*.json' -o -name '*.md' -o -name '*.env' -o -name '*.env.example' -o -name '.env' \
             -o -name '.env.example' -o -name '.gitignore' -o -name '.gitattributes' -o -name '.dockerignore' -o -name 'Dockerfile*' \
             -o -name 'crontab' -o -name '*.html' -o -name '*.css' -o -name '*.js' -o -name '*.xml' -o -name '*.dist' \) -print0)
echo "[eol] done, $changed file(s) converted"
