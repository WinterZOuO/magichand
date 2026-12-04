<?php

namespace MagicBusiness\Services\Payments;

/** A verified webhook delivery in provider-neutral form. Carries no card data and no personal data. */
final class ProviderEvent
{
    public const PAYMENT_SUCCEEDED = 'PAYMENT_SUCCEEDED';
    public const PAYMENT_FAILED = 'PAYMENT_FAILED';
    public const REFUND_SUCCEEDED = 'REFUND_SUCCEEDED';
    public const IGNORED = 'IGNORED';

    /** @var string provider name */
    public $provider;
    /** @var string provider event id: the idempotency key of the delivery */
    public $id;
    /** @var string one of the constants above */
    public $type;
    /** @var string the provider's own event type, for the audit trail */
    public $rawType;
    /** @var string|null our order number (client reference) when the event carries it */
    public $orderNo;
    /** @var string|null provider transaction id (payment intent / charge) */
    public $txnId;
    /** @var int|null integer minor units */
    public $amountMinor;
    /** @var string|null ISO currency, upper case */
    public $currency;
    /** @var string|null provider failure code for failed payments */
    public $failureCode;
    /** @var string|null provider refund id */
    public $refundTxnId;

    public function __construct(string $provider, string $id, string $type, string $rawType, ?string $orderNo, ?string $txnId, ?int $amountMinor, ?string $currency, ?string $failureCode = null, ?string $refundTxnId = null)
    {
        $this->provider = $provider;
        $this->id = $id;
        $this->type = $type;
        $this->rawType = $rawType;
        $this->orderNo = $orderNo;
        $this->txnId = $txnId;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->failureCode = $failureCode;
        $this->refundTxnId = $refundTxnId;
    }

    /** Bounded, normalised JSON stored with the event (mh_payment_events.payload). */
    public function summaryJson(): string
    {
        return (string) json_encode([
            'type' => $this->type, 'provider_type' => $this->rawType, 'order_no' => $this->orderNo, 'txn_id' => $this->txnId,
            'amount_minor' => $this->amountMinor, 'currency' => $this->currency, 'failure_code' => $this->failureCode, 'refund_txn_id' => $this->refundTxnId,
        ], JSON_UNESCAPED_SLASHES);
    }
}
