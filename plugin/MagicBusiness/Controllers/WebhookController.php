<?php

namespace MagicBusiness\Controllers;

use MagicBusiness\Services\Container;
use MagicBusiness\Services\Logger;
use MagicBusiness\Services\ServiceException;

/**
 * Payment-provider webhook receiver (called by Controllers/webhook.json.php). Providers authenticate by SIGNATURE over the
 * raw body, not by session or CSRF token, so this endpoint has none of those. It only ever hands the raw body to
 * PaymentService::handleWebhook, which verifies the signature before anything else and settles at most once per event id.
 *
 * Answers: 200 for every delivery that was understood (including duplicates and events that were recorded but ignored: a
 * retry would not change them), 400 for a bad signature or body, 404 for a provider that is not enabled, 405/413/429 for
 * transport-level refusals, 500 for anything unexpected (the provider retries).
 */
final class WebhookController
{
    public const MAX_BODY_BYTES = 262144;

    /**
     * @param array<string,string> $headers header names in lower case
     * @return array{status:int,body:array<string,mixed>,headers:array<string,string>}
     */
    public static function handle(Container $c, string $method, string $provider, string $rawBody, array $headers, string $ip): array
    {
        if (strtoupper($method) !== 'POST') {
            return self::reply(405, ['error' => true, 'code' => 'bad_request', 'message' => 'POST required'], ['Allow' => 'POST']);
        }
        if (preg_match('/^[a-z]{3,20}$/', $provider) !== 1) {
            return self::reply(404, ['error' => true, 'code' => 'not_found', 'message' => 'Unknown provider']);
        }
        if (strlen($rawBody) > self::MAX_BODY_BYTES) {
            return self::reply(413, ['error' => true, 'code' => 'bad_request', 'message' => 'Body too large']);
        }
        try {
            $c->rateLimiter()->hit('webhook:' . $ip, 600, 60);
            $result = $c->payments()->handleWebhook($provider, $rawBody, $headers);
            return self::reply(200, ['error' => false, 'data' => ['status' => $result['status'], 'event_id' => $result['event_id']]]);
        } catch (ServiceException $e) {
            if ($e->errorCode() === ServiceException::RATE_LIMITED) {
                return self::reply(429, ['error' => true, 'code' => 'rate_limited', 'message' => 'Too many requests'], ['Retry-After' => (string) max(1, $e->retryAfter)]);
            }
            if ($e->errorCode() === ServiceException::BAD_REQUEST) {
                // Count failed verifications per source; a flood of forged deliveries gets throttled, valid ones are unaffected.
                try {
                    $c->rateLimiter()->hit('webhook-fail:' . $ip, 20, 60);
                } catch (ServiceException $limited) {
                    return self::reply(429, ['error' => true, 'code' => 'rate_limited', 'message' => 'Too many requests'], ['Retry-After' => (string) max(1, $limited->retryAfter)]);
                } catch (\Throwable $ignored) {
                    // the counter is a throttle, not a requirement for answering
                }
            }
            return self::reply($e->httpStatus(), ['error' => true, 'code' => $e->errorCode(), 'message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Logger::error('webhook failed', ['provider' => $provider, 'exception' => get_class($e), 'message' => $e->getMessage()]);
            return self::reply(500, ['error' => true, 'code' => 'internal', 'message' => 'Temporary failure, retry later']);
        }
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,string> $headers
     * @return array{status:int,body:array<string,mixed>,headers:array<string,string>}
     */
    private static function reply(int $status, array $body, array $headers = []): array
    {
        return ['status' => $status, 'body' => $body, 'headers' => $headers];
    }
}
