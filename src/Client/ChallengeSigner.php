<?php

declare(strict_types=1);

namespace X402\Client;

use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use stdClass;
use X402\Exceptions\NoPayableOfferException;
use X402\Exceptions\X402Exception;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;
use X402\Protocol\Version;
use X402\Schemes\Evm\AuthorizationSigner;
use X402\Schemes\Evm\Constants;
use X402\Schemes\Evm\Eip712Hasher;
use X402\Schemes\Evm\ExactScheme;
use X402\Schemes\Evm\NetworkRegistry;
use X402\Support\JsonReader;

/**
 * Turns a 402 response into a paid request. Sends nothing itself, so any HTTP
 * client can use it. `PayingClient` is the PSR-18 version.
 *
 * Signs the first offer that is within the `SpendingLimits` and that it can
 * sign: EIP-3009 on an EVM network. An offer that charges before the page is
 * delivered (`extra.paymentFlow` is `upfront`) is signed only when no other
 * offer fits.
 */
final readonly class ChallengeSigner
{
    /**
     * The server can charge a signed payment until it expires, also after the
     * client gave up on it.
     */
    private const int MAX_TIMEOUT_SECONDS = 86400;

    /**
     * @param  Version  $version  Used when the 402 has no `PAYMENT-REQUIRED`
     *                            header. Only v1 servers leave it out, which
     *                            is why this stays V1 while the server classes
     *                            default to V2.
     */
    public function __construct(
        private Wallet $wallet,
        private SpendingLimits $limits = new SpendingLimits(),
        private Version $version = Version::V1,
        private Eip712Hasher $hasher = new Eip712Hasher(),
    ) {}

    /**
     * @param  RequestInterface  $request  The request that got the 402.
     *
     * @throws NoPayableOfferException When no offer is within the limits and signable. Nothing is signed.
     * @throws X402Exception When the 402 is not a valid challenge.
     */
    public function answer(RequestInterface $request, ResponseInterface $response): SignedRetry
    {
        // Trust the server's wire over our config: presence of
        // `PAYMENT-REQUIRED` means v2.
        $v2Header = Version::V2->challengeHeader();
        $version = $v2Header !== null && $response->hasHeader($v2Header) ? Version::V2 : $this->version;

        $refusals = [];
        $upfront = null;

        $challenge = $this->challenge($response, $version);
        $extensions = $version === Version::V2 ? $this->extensions($challenge) : null;

        foreach ($this->offers($challenge) as $sent) {
            try {
                $offer = $this->parseOffer($sent);
                $domain = $this->resolveDomain($offer);
                $isUpfront = $this->isUpfront($offer);
                $refusal = $this->limits->refusal($offer);
            } catch (X402Exception|JsonException $exception) {
                $refusals[] = $exception->getMessage();

                continue;
            }

            if ($refusal !== null) {
                $refusals[] = sprintf('Offer on %s: %s', $offer->network, $refusal);

                continue;
            }

            if ($isUpfront) {
                $upfront ??= [$offer, $domain, $sent, $extensions];

                continue;
            }

            return $this->retry($request, $version, $offer, $domain, $sent, $extensions);
        }

        if ($upfront !== null) {
            return $this->retry($request, $version, ...$upfront);
        }

        throw new NoPayableOfferException($refusals);
    }

    /**
     * The challenge as objects: an array would turn `{}` into `[]` when a part
     * of it is sent back.
     */
    private function challenge(ResponseInterface $response, Version $version): stdClass
    {
        $challengeHeader = $version->challengeHeader();
        $headerLine = $challengeHeader !== null ? $response->getHeaderLine($challengeHeader) : '';
        $json = $headerLine === '' ? (string) $response->getBody() : (string) base64_decode($headerLine, true);

        try {
            $challenge = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new X402Exception('Could not decode 402 challenge body: ' . $jsonException->getMessage(), $jsonException->getCode(), previous: $jsonException);
        }

        return $challenge instanceof stdClass ? $challenge : new stdClass();
    }

    /**
     * @return non-empty-list<mixed>
     */
    private function offers(stdClass $challenge): array
    {
        $offers = $challenge->accepts ?? null;

        if (! is_array($offers) || $offers === []) {
            throw new X402Exception('402 response contained no challenges.');
        }

        return array_values($offers);
    }

    /**
     * Spec v2 §5.1.2: the client sends the extensions of the server back.
     *
     * @return array<string, mixed>|null
     */
    private function extensions(stdClass $challenge): ?array
    {
        $extensions = $challenge->extensions ?? null;

        if (! $extensions instanceof stdClass) {
            return null;
        }

        /** @var array<string, mixed> $fields */
        $fields = get_object_vars($extensions);

        return $fields;
    }

    private function parseOffer(mixed $sent): PaymentRequired
    {
        $offer = json_decode(json_encode($sent, JSON_THROW_ON_ERROR), true);

        if (! $sent instanceof stdClass || ! is_array($offer)) {
            throw new X402Exception('402 challenge entry is not an object.');
        }

        /** @var array<string, mixed> $offer */
        $timeout = JsonReader::int($offer, 'maxTimeoutSeconds', default: 60);

        if ($timeout <= 0 || $timeout > self::MAX_TIMEOUT_SECONDS) {
            throw new X402Exception(sprintf('402 challenge: maxTimeoutSeconds %d is not between 1 and %d.', $timeout, self::MAX_TIMEOUT_SECONDS));
        }

        return new PaymentRequired(
            scheme: JsonReader::string($offer, 'scheme', '402 challenge'),
            network: JsonReader::string($offer, 'network', '402 challenge'),
            // v2 wire uses `amount`; v1 wire uses `maxAmountRequired`. Accept either.
            amount: JsonReader::stringOrNull($offer, 'amount')
                ?? JsonReader::string($offer, 'maxAmountRequired', '402 challenge'),
            asset: JsonReader::string($offer, 'asset', '402 challenge'),
            payTo: JsonReader::string($offer, 'payTo', '402 challenge'),
            maxTimeoutSeconds: $timeout,
            resource: JsonReader::stringOrNull($offer, 'resource'),
            description: JsonReader::stringOrNull($offer, 'description'),
            mimeType: JsonReader::stringOrNull($offer, 'mimeType'),
            extra: JsonReader::arrayOrEmpty($offer, 'extra'),
        );
    }

    /**
     * The EIP-712 domain to sign with.
     *
     * The offer's `extra.name` and `extra.version` win. When the server leaves
     * them out, `NetworkRegistry` knows them for USDC (`"USDC"` on Base
     * Sepolia, `"USD Coin"` on mainnet). It does not know them for any other
     * token, and a wrong name gives a signature the token refuses.
     *
     * @return array{name: string, version: string, chainId: int, verifyingContract: string}
     *
     * @throws X402Exception When this class cannot sign the offer.
     */
    private function resolveDomain(PaymentRequired $offer): array
    {
        $method = JsonReader::stringOrNull($offer->extra, 'assetTransferMethod') ?? Constants::TRANSFER_METHOD_EIP3009;

        if ($offer->scheme !== ExactScheme::NAME || $method !== Constants::TRANSFER_METHOD_EIP3009) {
            throw new X402Exception(sprintf('Offer on %s: cannot sign scheme "%s" with transfer method "%s".', $offer->network, $offer->scheme, $method));
        }

        // v1 servers name the network by slug ("base-sepolia").
        $network = NetworkRegistry::toCaip2($offer->network);

        if (preg_match('/^eip155:([1-9]\d*)$/D', $network, $matches) !== 1) {
            throw new X402Exception(sprintf('Offer on %s: not a known EVM network.', $offer->network));
        }

        foreach ([$offer->asset, $offer->payTo] as $address) {
            if (preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) !== 1) {
                throw new X402Exception(sprintf('Offer on %s: "%s" is not an EVM address.', $offer->network, $address));
            }
        }

        $known = NetworkRegistry::get($network);
        $isUsdc = $known !== null && strcasecmp($known['asset'], $offer->asset) === 0;

        $name = JsonReader::stringOrNull($offer->extra, 'name') ?? ($isUsdc ? $known['eip712Name'] : null);
        $version = JsonReader::stringOrNull($offer->extra, 'version') ?? ($isUsdc ? $known['eip712Version'] : null);

        if ($name === null || $version === null) {
            throw new X402Exception(sprintf(
                'Offer on %s: EIP-712 domain unresolved. `extra` lacks "name" or "version", and NetworkRegistry does not know token %s.',
                $offer->network,
                $offer->asset,
            ));
        }

        return [
            'name' => $name,
            'version' => $version,
            'chainId' => (int) $matches[1],
            'verifyingContract' => $offer->asset,
        ];
    }

    /**
     * Whether the server charges before it delivers the page.
     *
     * @throws X402Exception When `exact` does not have this payment flow.
     * @throws JsonException
     */
    private function isUpfront(PaymentRequired $offer): bool
    {
        $flow = $offer->extra['paymentFlow'] ?? 'authorization';

        return match ($flow) {
            'authorization' => false,
            'upfront' => true,
            default => throw new X402Exception(sprintf('Offer on %s: cannot pay with payment flow %s.', $offer->network, json_encode($flow, JSON_THROW_ON_ERROR))),
        };
    }

    /**
     * @param  array{name: string, version: string, chainId: int, verifyingContract: string}  $domain
     * @param  array<string, mixed>|null  $extensions
     */
    private function retry(RequestInterface $request, Version $version, PaymentRequired $offer, array $domain, mixed $sent, ?array $extensions): SignedRetry
    {
        $signature = $this->sign($offer, $domain, $version, $sent, $extensions);

        return new SignedRetry(
            request: $request->withHeader($version->signatureHeader(), $signature->toHeader()),
            challenge: $offer,
            signature: $signature,
        );
    }

    /**
     * @param  array{name: string, version: string, chainId: int, verifyingContract: string}  $domain
     * @param  array<string, mixed>|null  $extensions
     */
    private function sign(PaymentRequired $offer, array $domain, Version $version, mixed $sent, ?array $extensions): PaymentSignature
    {
        $now = time();
        $message = [
            'from' => $this->wallet->address(),
            'to' => $offer->payTo,
            'value' => $offer->amount,
            // Spec v2 §5.2.2: uint256 fields travel as decimal strings.
            'validAfter' => (string) ($now - 5),
            'validBefore' => (string) ($now + $offer->maxTimeoutSeconds),
            'nonce' => AuthorizationSigner::randomNonce(),
        ];

        return new PaymentSignature(
            scheme: $offer->scheme,
            network: $offer->network,
            payload: [
                'signature' => $this->wallet->signDigest($this->hasher->digest($domain, $message)),
                'authorization' => $message,
            ],
            x402Version: $version->toInt(),
            // Spec v2 §5.2: clients MUST send the chosen offer back, so the
            // server knows which entry of `accepts[]` this pays.
            accepted: $version === Version::V2 ? $offer : null,
            extensions: $extensions,
            acceptedAsSent: $version === Version::V2 && $sent instanceof stdClass ? $sent : null,
        );
    }
}
