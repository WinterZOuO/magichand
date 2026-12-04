<?php

namespace MagicBusiness\Services\Payments;

/** Outcome of asking a provider for a refund: done now, or accepted and confirmed later by a webhook. */
final class RefundResult
{
    public const SUCCEEDED = 'SUCCEEDED';
    public const PENDING = 'PENDING';

    /** @var string */
    public $status;
    /** @var string|null */
    public $refundTxnId;

    public function __construct(string $status, ?string $refundTxnId)
    {
        $this->status = $status;
        $this->refundTxnId = $refundTxnId;
    }
}
