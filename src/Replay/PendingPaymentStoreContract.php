<?php

declare(strict_types=1);

namespace X402\Replay;

/**
 * Remembers payments that `PaymentEnforcer` could not finish, so the buyer
 * can send the same payment again: the settlement is still pending, the
 * facilitator could not be reached, or the page failed.
 *
 * Without this store such a payment is refused as a replay, because its
 * nonce is already claimed.
 */
interface PendingPaymentStoreContract
{
    public function remember(string $key, string $state, int $ttlSeconds): void;

    /**
     * Return the state and delete it, in one atomic step (Redis `GETDEL`).
     *
     * If two requests can both take the same key, the buyer can get the
     * content twice for one payment. An EIP-3009 or Permit2 payment cannot
     * be charged twice: the token accepts each authorization once.
     */
    public function take(string $key): ?string;
}
