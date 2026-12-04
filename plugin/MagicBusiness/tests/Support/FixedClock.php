<?php

use MagicBusiness\Services\Clock;

/** Controllable clock for tests: expiry, hold periods and replay windows become deterministic. */
final class FixedClock implements Clock
{
    /** @var DateTimeImmutable */
    private $now;

    public function __construct(string $utc = '2026-12-04 08:00:00')
    {
        $this->now = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string $utc): void
    {
        $this->now = new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }

    /** e.g. advance('+8 days') */
    public function advance(string $modifier): void
    {
        $this->now = $this->now->modify($modifier);
    }
}
