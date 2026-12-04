<?php
/**
 * Idempotently point the Streamer at the private Encoder (same-origin /Encoder/).
 *
 * Why: the official installer seeds configurations.encoderURL with the PUBLIC
 * encoder (https://encoder1.wwbn.net/) unless a bundled "Encoder/" directory
 * exists in the Streamer tree (install/installer.php installerSeed()). Our
 * Encoder is a separate container, so we set the value explicitly.
 *
 * Plain parameterised SQL on one DATA row; no schema change, no core file touched.
 * (Configuration::save() cannot be used from a CLI: it requires a logged-in admin.)
 *
 * Usage: php set-encoder-url.php https://localhost:8443/Encoder/
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only');
}
$url = $argv[1] ?? '';
$parts = parse_url($url);
if (!$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
    fwrite(STDERR, "set-encoder-url: invalid URL\n");
    exit(2);
}
$url = rtrim($url, '/') . '/';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli(
    getenv('DB_MYSQL_HOST') ?: 'db',
    getenv('DB_MYSQL_USER'),
    (string) getenv('DB_MYSQL_PASSWORD'),
    getenv('DB_MYSQL_NAME'),
    (int) (getenv('DB_MYSQL_PORT') ?: 3306)
);
$db->set_charset('utf8mb4');

$res = $db->query('SELECT encoderURL FROM configurations WHERE id = 1');
$row = $res ? $res->fetch_assoc() : null;
if (!$row) {
    fwrite(STDERR, "set-encoder-url: configurations row not found (is AVideo installed?)\n");
    exit(3);
}
if (rtrim((string) $row['encoderURL'], '/') . '/' === $url) {
    echo "set-encoder-url: already {$url}\n";
    exit(0);
}
$stmt = $db->prepare('UPDATE configurations SET encoderURL = ?, modified = NOW() WHERE id = 1');
$stmt->bind_param('s', $url);
$stmt->execute();
echo "set-encoder-url: encoderURL changed to {$url}\n";
