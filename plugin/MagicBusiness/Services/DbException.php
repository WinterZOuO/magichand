<?php

namespace MagicBusiness\Services;

/** Database failure. Carries the MariaDB error number; the message may contain SQL details: never show it to users. */
final class DbException extends \RuntimeException
{
    /** @var int */
    public $errno;

    public function __construct(string $message, int $errno = 0, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->errno = $errno;
    }

    public function isDuplicateKey(): bool
    {
        return $this->errno === 1062;
    }

    /** Deadlock (1213) or lock wait timeout (1205): the caller may retry the whole transaction. */
    public function isRetryable(): bool
    {
        return $this->errno === 1213 || $this->errno === 1205;
    }
}
