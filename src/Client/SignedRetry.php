<?php

declare(strict_types=1);

namespace X402\Client;

use Psr\Http\Message\RequestInterface;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

/**
 * A request that answers a 402, ready to send.
 *
 * Keep it when the server answers 202 (settlement pending) or fails: sending
 * `$request` again uses the same payment, so the buyer is not charged twice.
 */
final readonly class SignedRetry
{
    /**
     * @param  RequestInterface  $request  The original request with the payment header.
     * @param  PaymentRequired  $challenge  The offer this payment is for.
     */
    public function __construct(
        public RequestInterface $request,
        public PaymentRequired $challenge,
        public PaymentSignature $signature,
    ) {}
}
