#!/usr/bin/env bash
# THE test command for the MagicBusiness plugin (Phase 0 and the base for Phase 1).
#
#   bash deployment/scripts/run-tests.sh                   # all suites (unit + DB integration)
#   bash deployment/scripts/run-tests.sh --testsuite unit  # unit only (no database needed)
#   bash deployment/scripts/run-tests.sh --filter Migrator # any PHPUnit option is passed through
#
# What happens: a throw-away container of the test image (Streamer image + locked PHPUnit 12, see
# deployment/tests/) starts with the plugin mounted at plugin/MagicBusiness. Integration tests create/drop private
# mh_test_<random> schemas on the MariaDB service with an account that can ONLY touch mh_test_%
# databases, so real AVideo / financial data can never be modified by tests.
set -Eeuo pipefail
export MSYS_NO_PATHCONV=1   # Git Bash on Windows must not rewrite the container paths below
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT"
exec docker compose --profile test run --rm --no-deps -T tests \
  php /opt/phpunit/vendor/bin/phpunit -c /workspace/tests/phpunit.xml.dist "$@"
