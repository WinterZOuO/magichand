#!/bin/bash
# Runs ONCE, when the MariaDB data volume is first initialised (official mariadb image
# convention: /docker-entrypoint-initdb.d). The image either sources or executes this file
# depending on its mode bit, so it must not rely on helper functions of the entrypoint.
#
# 1. The AVideo Encoder keeps its own database (the official compose uses a second MariaDB
#    container; one server with two databases saves ~150 MiB on this VM).
# 2. A restricted "test" account that can create/drop ONLY databases named mh_test_* so the
#    automated test suite can never touch real data.
set -Eeuo pipefail

: "${MARIADB_USER:?}" "${MARIADB_ROOT_PASSWORD:?}" "${ENCODER_DB_NAME:?}" "${MH_TEST_DB_USER:?}" "${MH_TEST_DB_PASSWORD:?}"

mariadb --protocol=socket -uroot -p"${MARIADB_ROOT_PASSWORD}" <<-EOSQL
	CREATE DATABASE IF NOT EXISTS \`${ENCODER_DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
	GRANT ALL PRIVILEGES ON \`${ENCODER_DB_NAME}\`.* TO '${MARIADB_USER}'@'%';

	CREATE USER IF NOT EXISTS '${MH_TEST_DB_USER}'@'%' IDENTIFIED BY '${MH_TEST_DB_PASSWORD}';
	GRANT ALL PRIVILEGES ON \`mh\_test\_%\`.* TO '${MH_TEST_DB_USER}'@'%';
	FLUSH PRIVILEGES;
EOSQL

echo "initdb: created ${ENCODER_DB_NAME} and restricted test account ${MH_TEST_DB_USER}"
