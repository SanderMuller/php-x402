<?php

declare(strict_types=1);

namespace X402\Client;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use X402\Protocol\Version;
use X402\Schemes\Evm\Eip712Hasher;

/**
 * PSR-18 decorator that pays automatically when a 402 is returned.
 *
 * Wraps any PSR-18 ClientInterface — works with Guzzle, Symfony HttpClient,
 * Laravel Http facade (via the underlying Guzzle client), Buzz, etc.
 *
 * Flow on each request:
 *   1. Send the inner client.
 *   2. If response is not 402, return as-is.
 *   3. Let `ChallengeSigner` pick the first offer within the spending limits
 *      and sign it.
 *   4. Resend with the payment header. Return that response.
 *
 * Calling `sendRequest()` again signs a new payment. After a 202 (settlement
 * pending) or a server error, that can pay twice. Use `ChallengeSigner`
 * yourself if you need to send the same payment again.
 */
final readonly class PayingClient implements ClientInterface
{
    private ChallengeSigner $signer;

    /**
     * @param  Version  $version  Used when the 402 has no `PAYMENT-REQUIRED` header. See `ChallengeSigner`.
     * @param  SpendingLimits  $limits  What to pay without asking. Default: $1 per payment, USDC only.
     */
    public function __construct(
        private ClientInterface $inner,
        Wallet $wallet,
        Eip712Hasher $hasher = new Eip712Hasher(),
        Version $version = Version::V1,
        SpendingLimits $limits = new SpendingLimits(),
    ) {
        $this->signer = new ChallengeSigner($wallet, $limits, $version, $hasher);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $response = $this->inner->sendRequest($request);

        if ($response->getStatusCode() !== 402) {
            return $response;
        }

        return $this->inner->sendRequest($this->signer->answer($request, $response)->request);
    }
}
