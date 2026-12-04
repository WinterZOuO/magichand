<?php

namespace MagicBusiness\Services;

final class SystemClock implements Clock
{
    public function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    /** MariaDB DATETIME literal for a UTC instant. */
    public static function sql(\DateTimeImmutable $t): string
    {
        return $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** Parse a database DATETIME (UTC). */
    public static function parse(string $sql): \DateTimeImmutable
    {
        return new \DateTimeImmutable($sql, new \DateTimeZone('UTC'));
    }
}
