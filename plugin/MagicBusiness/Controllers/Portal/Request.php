<?php

namespace MagicBusiness\Controllers\Portal;

/**
 * One portal request, reduced to plain values. The front controller fills it from PHP's globals and the AVideo session
 * (it is the only place that does); everything below it is testable without a web server.
 */
final class Request
{
    /**
     * Name of the query/form parameter that selects the page. NOT "page": AVideo's objects/security.php turns $_GET/$_POST/
     * $_REQUEST["page"] into an integer on every request, which would destroy a page name.
     */
    public const PAGE_PARAM = 'section';

    /** @var string GET or POST (anything else is refused by the portal) */
    public $method;
    /** @var array<string,mixed> */
    public $query;
    /** @var array<string,mixed> */
    public $post;
    /** @var int signed-in AVideo users.id, 0 when anonymous */
    public $usersId;
    /** @var string */
    public $sessionId;
    /** @var string */
    public $ip;
    /** @var string|null value of the Origin header */
    public $origin;
    /** @var bool the caller wants JSON instead of HTML */
    public $json;

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function __construct(string $method, array $query, array $post, int $usersId, string $sessionId, string $ip, ?string $origin, bool $json)
    {
        $this->method = strtoupper($method);
        $this->query = $query;
        $this->post = $post;
        $this->usersId = max(0, $usersId);
        $this->sessionId = $sessionId;
        $this->ip = $ip;
        $this->origin = $origin;
        $this->json = $json;
    }

    /** Requested page name (a safe identifier, "" when malformed). */
    public function page(): string
    {
        $p = $this->query[self::PAGE_PARAM] ?? 'dashboard';
        return is_string($p) && preg_match('/^[a-z][a-z_]{0,31}$/', $p) === 1 ? $p : '';
    }

    /** Requested action name of a POST (a safe identifier, "" when missing or malformed). */
    public function action(): string
    {
        $a = $this->post['action'] ?? '';
        return is_string($a) && preg_match('/^[a-z][a-z_]{0,31}$/', $a) === 1 ? $a : '';
    }

    /**
     * Trimmed text input (POST first, then the query string); arrays and other types give "".
     *
     * AVideo's objects/security.php runs before any plugin code and turns every parameter whose name ends in "_id" into a
     * PHP integer (0 when it was empty or not a number). Those reach this class as ints, not strings, so an int is read
     * as its decimal text (0 as "", meaning "not given"). Tests that feed strings only would never notice this.
     */
    public function str(string $key, int $max = 500): string
    {
        $v = $this->post[$key] ?? $this->query[$key] ?? '';
        if (is_int($v)) {
            $v = $v === 0 ? '' : (string) $v;
        }
        return is_string($v) ? mb_substr(trim(str_replace("\0", '', $v)), 0, $max, 'UTF-8') : '';
    }

    /** Positive integer input, 0 when missing or not a plain number. */
    public function int(string $key): int
    {
        $v = $this->str($key, 18);
        return preg_match('/^[1-9]\d{0,17}$/', $v) === 1 ? (int) $v : 0;
    }

    /** Checkbox-style flag: "1", "on", "true" or "yes". */
    public function flag(string $key): bool
    {
        return in_array(strtolower($this->str($key, 5)), ['1', 'on', 'true', 'yes'], true);
    }
}
