<?php

namespace MagicBusiness\Services\Payments;

/** Result of creating a checkout at a provider: where to send the buyer's browser and the provider's reference. */
final class CheckoutSession
{
    /** @var string */
    public $sessionId;
    /** @var string */
    public $redirectUrl;

    public function __construct(string $sessionId, string $redirectUrl)
    {
        $this->sessionId = $sessionId;
        $this->redirectUrl = $redirectUrl;
    }
}
