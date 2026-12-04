<?php

namespace MagicBusiness\Controllers;

use MagicBusiness\Services\Logger;
use MagicBusiness\Services\StatusService;

/**
 * Admin action "run pending migrations" (called by Controllers/migrate.json.php).
 * Authorization is enforced HERE, server-side: admin session + POST + AVideo CSRF token.
 */
final class MigrationsController
{
    /** @return array{status:int,body:array} */
    public static function handle(string $method, bool $isAdmin, bool $csrfOk): array
    {
        if (!$isAdmin) {
            return ['status' => 403, 'body' => ['error' => true, 'msg' => 'Permission denied']];
        }
        if (strtoupper($method) !== 'POST') {
            return ['status' => 405, 'body' => ['error' => true, 'msg' => 'POST required']];
        }
        if (!$csrfOk) {
            return ['status' => 403, 'body' => ['error' => true, 'msg' => 'Invalid or missing CSRF token']];
        }
        try {
            $result = StatusService::runMigrations();
        } catch (\Throwable $e) {
            Logger::error('migrate endpoint failed', ['exception' => get_class($e), 'message' => $e->getMessage()]);
            return ['status' => 500, 'body' => ['error' => true, 'msg' => 'Migration failed; see the AVideo log']];
        }
        return [
            'status' => $result['ok'] ? 200 : 500,
            'body' => ['error' => !$result['ok'], 'applied' => $result['applied'], 'msg' => $result['ok'] ? 'ok' : (string) $result['error']],
        ];
    }
}
