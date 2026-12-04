<?php

namespace MagicBusiness\Services;

/** Source of "now" (UTC). Injected everywhere so expiry, hold periods and replay windows are testable. */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
