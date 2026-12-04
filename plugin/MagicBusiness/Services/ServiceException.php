<?php

namespace MagicBusiness\Services;

/**
 * Business-rule failure with a stable machine-readable code (see docs/phase-1/API-SPECIFICATION.md).
 * The message is safe to show to the user; internal details never go into it.
 */
final class ServiceException extends \RuntimeException
{
    public const VALIDATION = 'validation';
    public const FORBIDDEN = 'forbidden';
    public const NOT_FOUND = 'not_found';
    public const CONFLICT = 'conflict';
    public const STATE = 'state';
    public const RATE_LIMITED = 'rate_limited';
    public const PROVIDER = 'provider';
    /** Malformed or unauthenticated machine input (webhook with a bad signature or body). */
    public const BAD_REQUEST = 'bad_request';
    /** A state-changing request without a valid CSRF token or from another origin. */
    public const CSRF = 'csrf';
    /** The caller is not signed in. */
    public const UNAUTHENTICATED = 'unauthenticated';
    /** Unexpected failure: the details are logged, never shown. */
    public const INTERNAL = 'internal';

    private const HTTP = [
        self::VALIDATION => 422, self::FORBIDDEN => 403, self::NOT_FOUND => 404, self::CONFLICT => 409,
        self::STATE => 409, self::RATE_LIMITED => 429, self::PROVIDER => 502, self::BAD_REQUEST => 400,
        self::CSRF => 403, self::UNAUTHENTICATED => 401, self::INTERNAL => 500,
    ];

    /** @var string */
    private $errorCode;
    /** @var int seconds, for rate limiting */
    public $retryAfter = 0;

    public function __construct(string $errorCode, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return self::HTTP[$this->errorCode] ?? 400;
    }

    public static function validation(string $message): self
    {
        return new self(self::VALIDATION, $message);
    }

    public static function forbidden(string $message = 'Permission denied'): self
    {
        return new self(self::FORBIDDEN, $message);
    }

    public static function notFound(string $message = 'Not found'): self
    {
        return new self(self::NOT_FOUND, $message);
    }

    public static function conflict(string $message): self
    {
        return new self(self::CONFLICT, $message);
    }

    public static function state(string $message): self
    {
        return new self(self::STATE, $message);
    }

    public static function provider(string $message): self
    {
        return new self(self::PROVIDER, $message);
    }

    public static function badRequest(string $message): self
    {
        return new self(self::BAD_REQUEST, $message);
    }

    public static function csrf(): self
    {
        return new self(self::CSRF, 'Your session expired or the request did not come from this site. Reload the page and try again.');
    }

    public static function unauthenticated(): self
    {
        return new self(self::UNAUTHENTICATED, 'Sign in first');
    }

    public static function internal(): self
    {
        return new self(self::INTERNAL, 'Something went wrong. Please try again later.');
    }

    public static function rateLimited(int $retryAfter): self
    {
        $e = new self(self::RATE_LIMITED, 'Too many requests, please try again later');
        $e->retryAfter = max(1, $retryAfter);
        return $e;
    }
}
