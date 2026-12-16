<?php

declare(strict_types=1);

namespace X402\Facilitator;

use InvalidArgumentException;
use X402\Errors\ErrorReason;

/**
 * Settlement receipt from the facilitator.
 *
 * Spec v2 §5.3.2 fields: `success` (bool, required), `transaction` (string,
 * required, empty when none was sent), `network` (string, required), `payer`
 * (optional), `amount` (optional — actual settled atomic units, used by
 * the `upto` scheme), `errorReason` (optional).
 *
 * **Pending state.** Async-settlement facilitators accept the
 * authorization synchronously and post the on-chain outcome later via
 * webhook. Build a pending receipt with `SettleResult::pending(...)` and
 * detect it with `isPending()`. The ctor enforces the invariant that
 * `success === true` and a non-empty `tracker` are mutually exclusive —
 * a code path short-circuiting on `success` would otherwise persist a
 * settled row for an unsettled payment.
 */
final readonly class SettleResult
{
    /**
     * Reasons that leave open whether the transfer went through: the nonce is
     * used, or sending or confirming the transaction failed. From the official
     * TypeScript, Python and Go facilitators and the CDP API.
     */
    private const string UNCLEAR_REASONS = '/nonce|^settle_|^unexpected_|transaction_failed|transaction_state|execute_transfer/i';

    /**
     * @param  array<string, mixed>|null  $extensions  v2 extension payloads echoed by the facilitator.
     */
    public function __construct(
        public bool $success,
        public string $transaction,
        public string $network,
        public string $payer,
        public ?string $errorReason = null,
        /**
         * v2 only — actual atomic-unit amount settled. Equals the
         * authorized maximum on `exact` schemes; can be less on `upto`.
         */
        public ?string $amount = null,
        public ?array $extensions = null,
        /**
         * Facilitator-issued correlation id surfaced for async settlement.
         * Non-null + non-empty on pending receipts; null otherwise. The
         * webhook consumer matches inbound deliveries against this value.
         * Equals `transaction` when the facilitator reported
         * `settlement_pending`, which has no correlation id.
         */
        public ?string $tracker = null,
    ) {
        if ($success && $tracker !== null && $tracker !== '') {
            throw new InvalidArgumentException(
                'SettleResult cannot be both success=true and have a non-empty tracker; '
                . 'use SettleResult::pending() for in-flight settlements.',
            );
        }
    }

    /**
     * Factory for an in-flight (async) settlement receipt. The buyer has
     * a signed authorization but the on-chain transfer has not confirmed
     * — the host MUST NOT deliver the wrapped response until a settlement
     * webhook or a repeated `settle()` confirms it.
     *
     * @param  string  $transaction  Set it when the transaction is already sent but not confirmed (spec v2 §9, `settlement_pending`). `PaymentEnforcer` can then finish the payment when the buyer sends it again.
     */
    public static function pending(string $tracker, string $network, string $payer = '', string $transaction = ''): self
    {
        if ($tracker === '') {
            throw new InvalidArgumentException('SettleResult::pending() requires a non-empty tracker.');
        }

        return new self(
            success: false,
            transaction: $transaction,
            network: $network,
            payer: $payer,
            errorReason: $transaction === '' ? null : ErrorReason::SettlementPending->value,
            tracker: $tracker,
        );
    }

    public function isPending(): bool
    {
        return ! $this->success && $this->tracker !== null && $this->tracker !== '';
    }

    /**
     * Whether the buyer may have been charged, also when the settlement failed.
     *
     * A transaction that was sent is public. Somebody else can copy the
     * authorization from it and submit it first. The transfer then goes
     * through, and the transaction of the facilitator fails.
     *
     * A failure without a reason says nothing about the transfer, so it counts
     * as "may have been charged" too.
     */
    public function mayHaveCharged(): bool
    {
        return $this->success
            || $this->isPending()
            || $this->transaction !== ''
            || in_array($this->errorReason, [null, ''], true)
            || preg_match(self::UNCLEAR_REASONS, $this->errorReason) === 1;
    }

    /**
     * Whether this later answer ends a settlement that was pending.
     *
     * Only a success does, or a failure of the same transaction. Any other
     * failure (a facilitator that forgot the payment answers "nonce already
     * used") says nothing about the transaction that was sent, so the buyer
     * may still be charged.
     */
    public function concludes(self $pending): bool
    {
        if ($this->success) {
            return true;
        }

        return ! $this->isPending()
            && $this->transaction !== ''
            && strcasecmp($this->transaction, $pending->transaction) === 0;
    }
}
