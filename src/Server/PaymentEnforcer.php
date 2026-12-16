<?php

declare(strict_types=1);

namespace X402\Server;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use X402\Errors\ErrorReason;
use X402\Exceptions\InvalidPaymentException;
use X402\Extensions\RetryToken;
use X402\Facilitator\FacilitatorClient;
use X402\Facilitator\SettleResult;
use X402\Facilitator\VerifyResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentResponse;
use X402\Protocol\PaymentSignature;
use X402\Protocol\Version;
use X402\Replay\InMemoryNonceStore;
use X402\Replay\InMemoryPendingPaymentStore;
use X402\Replay\NonceStoreContract;
use X402\Replay\PendingPaymentStoreContract;
use X402\Schemes\Evm\Constants;
use X402\Schemes\Evm\ExactScheme;
use X402\Schemes\Evm\NetworkRegistry;
use X402\Schemes\ReplayKeyExtractor;
use X402\Schemes\SchemeContract;
use X402\Support\JsonReader;

/**
 * PSR-15 middleware that enforces the x402 spec on inbound requests.
 *
 * Flow:
 *   0. If a `shouldEnforce` predicate is configured and returns false,
 *      pass through to the inner handler without resolving challenges,
 *      claiming a nonce, or calling the facilitator. Lets adapters
 *      compose policy (bot detection, IP allowlists, geo, plan tier)
 *      around the protocol without wrapping the enforcer.
 *   1. Resolve PaymentRequired challenges via PriceTable. Empty list = free.
 *   2. No PAYMENT-SIGNATURE header → return 402 with PAYMENT-REQUIRED.
 *      A HEAD request gets the same 402 even with one; it is never charged.
 *   3. Has signature → decode, verify shape, claim nonce, call facilitator
 *      verify, pass to inner handler with the `VerifyResult` in the
 *      `x402.verify` attribute.
 *   4. The handler succeeded → settle, and only then send its response, with
 *      PAYMENT-RESPONSE attached. The handler threw or answered with an error
 *      (see `$shouldSettle`) → the buyer is not charged.
 *      The response gets `Cache-Control: private` unless the handler set its
 *      own, so a shared cache cannot serve it to the next visitor.
 *
 * The middleware is intentionally framework-agnostic — Laravel / Symfony
 * adapters wrap this and handle the resource → PriceTable lookup their
 * own way.
 *
 * **The handler runs before the buyer has paid.** The settlement can still
 * fail after it, and then the response is thrown away. Do work that cannot
 * be undone after the settlement instead, for example on `SettleSucceeded`
 * in `DispatchingFacilitator`. The payment must also outlive the handler:
 * `maxTimeoutSeconds` of the offer has to be longer than the handler takes.
 *
 * **Idempotency note:** the nonce is claimed BEFORE the facilitator
 * verifies. Concurrent attack requests with the same authorization are
 * rejected without hitting the facilitator (DoS protection). The
 * trade-off: if the facilitator refuses the payment after the claim, the
 * nonce is burned and the user must regenerate.
 *
 * **Unfinished payments:** the settlement can still be pending, the
 * facilitator can be unreachable, or the handler can fail. With a
 * `pendingPayments` store, the buyer can send the same payment again for
 * one hour, or until its authorization expires if it was never sent to
 * settle. It continues where it stopped, and the content is delivered
 * once. The handler can run again for it. Without the store, the second
 * attempt is refused as a replay.
 *
 * **Lost responses:** if the user's connection drops AFTER settle
 * succeeds but before the response reaches them, they cannot retry the
 * same signature — they paid but may not have received content. Hosts
 * that need full idempotency should layer a per-(nonce, from) response
 * cache on top of this middleware (`PaymentResponseCache`).
 */
final readonly class PaymentEnforcer implements MiddlewareInterface
{
    /**
     * The client chooses how long its payment stays valid. Caches do not keep
     * every lifetime: memcached reads more than 30 days as a date in 1970, and
     * a huge number overflows. The nonce would be forgotten at once.
     */
    private const int MAX_NONCE_TTL_SECONDS = 30 * 86400;

    private LoggerInterface $logger;

    /**
     * @param  array<string, SchemeContract>  $schemes  Keyed by scheme name (e.g. ["exact" => new ExactScheme]).
     * @param  Closure(ServerRequestInterface): string|ResourceResolver|null  $resourceResolver  Optional; default uses request URI path. Closure or `ResourceResolver` instance — invoked the same way.
     * @param  Closure(ServerRequestInterface): bool|EnforcementPolicy|null  $shouldEnforce  Optional gate. Returns false → skip enforcement (no challenge / nonce / facilitator). `null` (default) = always enforce.
     * @param  PendingPaymentStoreContract|null  $pendingPayments  Lets a buyer send an unfinished payment again. Share it between all workers, like the nonce store.
     * @param  Closure(ResponseInterface): bool|null  $shouldSettle  Optional. Tells from the page's response whether the page succeeded, so the buyer pays. Default: every status below 400, redirects too.
     */
    public function __construct(
        private PriceTable $priceTable,
        private FacilitatorClient $facilitator,
        private NonceStoreContract $nonceStore,
        private array $schemes,
        private ResponseFactoryInterface $responseFactory,
        private StreamFactoryInterface $streamFactory,
        private Version $version = Version::V2,
        private Closure|ResourceResolver|null $resourceResolver = null,
        private Closure|EnforcementPolicy|null $shouldEnforce = null,
        ?LoggerInterface $logger = null,
        private ?PendingPaymentStoreContract $pendingPayments = null,
        private ?Closure $shouldSettle = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Test- and dev-only factory. Wires `InMemoryNonceStore` and
     * `InMemoryPendingPaymentStore` (both process-local), the EVM `exact`
     * scheme, and a single PSR-17 factory.
     *
     * **Do NOT use in production.** `InMemoryNonceStore` is per-process
     * only; multi-worker deployments accept the same `(network, from,
     * nonce)` on different workers, breaking replay protection — the
     * handler can run several times for one payment. Production hosts use
     * the explicit constructor with an atomic nonce store (e.g.
     * `LaravelNonceStore` from laravel-x402, or a Redis `SETNX EX`
     * adapter implementing `NonceStoreContract`).
     *
     * @param  ResponseFactoryInterface&StreamFactoryInterface  $factory  PSR-17 impl that fulfils both contracts (e.g. `nyholm/psr7`).
     */
    public static function forTesting(
        PriceTable $priceTable,
        FacilitatorClient $facilitator,
        ResponseFactoryInterface&StreamFactoryInterface $factory,
        Version $version = Version::V2,
    ): self {
        return new self(
            priceTable: $priceTable,
            facilitator: $facilitator,
            nonceStore: new InMemoryNonceStore(),
            schemes: [ExactScheme::NAME => new ExactScheme()],
            responseFactory: $factory,
            streamFactory: $factory,
            version: $version,
            pendingPayments: new InMemoryPendingPaymentStore(),
        );
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($this->shouldEnforce !== null && ! ($this->shouldEnforce)($request)) {
            $this->logger->debug('x402: shouldEnforce skipped pipeline');

            return $handler->handle($request);
        }

        $resource = $this->resolveResource($request);
        $challenges = array_map(
            fn (PaymentRequired $offer): PaymentRequired => $this->completeOffer($offer, $request),
            $this->offersFor($resource),
        );

        if ($challenges === []) {
            return $handler->handle($request);
        }

        $headerLine = $request->getHeaderLine($this->version->signatureHeader());

        if ($headerLine === '') {
            $this->logger->debug('x402: challenge issued', ['resource' => $resource, 'count' => \count($challenges)]);

            return $this->challenge($challenges, 'Payment required.', fallbackResource: (string) $request->getUri());
        }

        // A HEAD response has no body, so the buyer would pay for nothing.
        // Refused before the nonce is claimed: the same payment still works
        // on the GET.
        if (strtoupper($request->getMethod()) === 'HEAD') {
            return $this->challenge(
                $challenges,
                'A HEAD request cannot be paid.',
                fallbackResource: (string) $request->getUri(),
            );
        }

        try {
            // Reuse the parse done by PaymentResponseCache (when present
            // in the chain) instead of re-decoding the header. Falls
            // back to a fresh parse so PaymentEnforcer still works
            // standalone.
            $cached = $request->getAttribute(PaymentResponseCache::PARSED_SIGNATURE_ATTR);
            $signature = RetryToken::strip($cached instanceof PaymentSignature ? $cached : PaymentSignature::fromHeader($headerLine));
            $challenge = $this->matchChallenge($signature, $challenges);
            $scheme = $this->schemeFor($signature->scheme);
            // Binds the exact payment to the exact request: a pending payment
            // for one page must not buy another. `$resource` can be the same
            // for several pages, such as a path without its query.
            $resendKey = substr(hash('sha256', implode("\0", [$request->getMethod(), (string) $request->getUri(), $resource, $headerLine])), 0, 48);
            $payment = $this->takeUnfinished($resendKey) ?? UnfinishedPayment::start();

            // A submitted payment passed this before. By now it may have
            // expired, or the price may have changed, while its transaction
            // can still confirm.
            if (! $payment->isSubmitted()) {
                $this->guardOffer($signature, $challenge);
                $scheme->verifyShape($signature, $challenge);
            }

            if (! $payment->isResend) {
                $this->guardReplay($scheme, $signature, $challenge);
            }
        } catch (InvalidPaymentException $invalidPaymentException) {
            $this->logger->warning('x402: invalid payment payload', ['reason' => $invalidPaymentException->getMessage()]);

            // Spec transport.md status table: malformed signatures → 400.
            // 402 is reserved for "no payment yet" + "facilitator rejected".
            return $this->challenge(
                $challenges,
                $invalidPaymentException->getMessage(),
                statusCode: 400,
                fallbackResource: (string) $request->getUri(),
            );
        }

        $this->logger->debug('x402: signature decoded', [
            'scheme' => $signature->scheme,
            'network' => $signature->network,
        ]);

        if ($payment->isSubmitted()) {
            $settle = $this->settle($signature, $challenge, $payment, $resendKey);

            return $settle->success
                ? $this->deliverCharged($settle, $payment, $resendKey, $handler, $request)
                : $this->unsettledResponse($settle, $payment, $resendKey, $challenges, $request);
        }

        try {
            $verify = $this->facilitator->verify($signature, $challenge);
        } catch (Throwable $throwable) {
            $this->rememberUnfinished($resendKey, $payment);

            throw $throwable;
        }

        if (! $verify->isValid) {
            $this->logger->info('x402: facilitator rejected', ['reason' => $verify->invalidReason]);

            return $this->challenge(
                $challenges,
                $verify->invalidReason ?? 'Payment rejected by facilitator.',
                fallbackResource: (string) $request->getUri(),
            );
        }

        $payment = $payment->withPayer($verify->payer);
        [$response, $isSuccessful] = $this->runPage($handler, $request, $verify, $payment, $resendKey);

        if (! $isSuccessful) {
            $this->logger->info('x402: page failed, buyer not charged', ['status' => $response->getStatusCode()]);

            return $response;
        }

        $settle = $this->settle($signature, $challenge, $payment, $resendKey);

        return $settle->success
            ? $this->withReceipt($response, $settle)
            : $this->unsettledResponse($settle, $payment, $resendKey, $challenges, $request);
    }

    /**
     * Run the page for a payment that an earlier attempt sent to settle. It
     * only runs when the buyer is charged for certain.
     */
    private function deliverCharged(
        SettleResult $settle,
        UnfinishedPayment $payment,
        string $resendKey,
        RequestHandlerInterface $handler,
        ServerRequestInterface $request,
    ): ResponseInterface {
        $verify = new VerifyResult(isValid: true, payer: $settle->payer === '' ? $payment->payer : $settle->payer);
        [$response, $isSuccessful] = $this->runPage($handler, $request, $verify, $payment->withSettlement($settle), $resendKey);

        // `PaymentResponseCache` keeps every 2xx that has a receipt, and would
        // answer the next attempt with this failed page.
        return $isSuccessful || $response->getStatusCode() >= 300 ? $this->withReceipt($response, $settle) : $response;
    }

    /**
     * @return array{ResponseInterface, bool} The response, and whether the page succeeded.
     */
    private function runPage(
        RequestHandlerInterface $handler,
        ServerRequestInterface $request,
        VerifyResult $verify,
        UnfinishedPayment $payment,
        string $resendKey,
    ): array {
        $isSuccessful = false;

        try {
            $response = $handler->handle($request->withAttribute('x402.verify', $verify));
            $isSuccessful = $this->isPageSuccessful($response);
        } finally {
            if (! $isSuccessful) {
                $this->rememberUnfinished($resendKey, $payment);
            }
        }

        // Also for a failed page: a shared cache would answer other buyers with it.
        return [
            $response->hasHeader('Cache-Control') ? $response : $response->withHeader('Cache-Control', 'private'),
            $isSuccessful,
        ];
    }

    /**
     * A redirect counts as a success, because it can point to the content.
     */
    private function isPageSuccessful(ResponseInterface $response): bool
    {
        return $this->shouldSettle instanceof Closure
            ? ($this->shouldSettle)($response)
            : $response->getStatusCode() < 400;
    }

    private function withReceipt(ResponseInterface $response, SettleResult $settle): ResponseInterface
    {
        $this->logger->debug('x402: payment settled', [
            'network' => $settle->network,
            'payer' => $settle->payer,
            'tx' => $settle->transaction,
        ]);

        $receipt = new PaymentResponse(
            success: true,
            transaction: $settle->transaction,
            network: $settle->network,
            payer: $settle->payer,
            // v2 settlement may report a different amount than authorized (upto scheme).
            amount: $settle->amount,
            extensions: $settle->extensions,
        );

        return $response->withHeader($this->version->responseHeader(), $receipt->toHeader());
    }

    /**
     * The answer to a payment that is pending or failed. It never has content
     * of the page, which may have run already.
     *
     * @param  list<PaymentRequired>  $challenges
     */
    private function unsettledResponse(
        SettleResult $settle,
        UnfinishedPayment $payment,
        string $resendKey,
        array $challenges,
        ServerRequestInterface $request,
    ): ResponseInterface {
        if ($settle->isPending()) {
            $this->logger->info('x402: settlement pending', [
                'network' => $settle->network,
                'tracker' => $settle->tracker,
                'tx' => $settle->transaction,
            ]);

            // Without a transaction, the facilitator reports the outcome by
            // webhook and the host decides how the buyer gets the content.
            if ($settle->transaction !== '') {
                $this->rememberUnfinished($resendKey, $payment->withSettlement($settle));
            }

            return $this->pendingResponse($settle);
        }

        $this->logger->warning('x402: settlement failed', ['reason' => $settle->errorReason]);

        $reason = $settle->errorReason ?? 'Settlement failed.';
        $mayHaveCharged = $payment->isAnswerLost || $settle->mayHaveCharged();

        return $this->challenge(
            $challenges,
            $mayHaveCharged ? sprintf(
                '%s: payer %s may have been charged. Check on chain before you pay again.',
                rtrim($reason, '.'),
                $settle->payer === '' ? $payment->payer ?? 'unknown' : $settle->payer,
            ) : $reason,
            // Clients answer a 402 with a new payment.
            statusCode: $mayHaveCharged ? 400 : 402,
            fallbackResource: (string) $request->getUri(),
        );
    }

    /**
     * The decoded path comes first, because routers decode `/%70remium` and
     * serve `/premium`. The encoded one could be free, or match a cheaper
     * pattern. A `resourceResolver` returns the name the price table knows,
     * so that name comes first.
     *
     * @return list<PaymentRequired>
     */
    private function offersFor(string $resource): array
    {
        $decoded = rawurldecode($resource);
        [$first, $second] = $this->resourceResolver === null ? [$decoded, $resource] : [$resource, $decoded];
        $offers = $this->priceTable->challengesFor($first);

        return $offers === [] && $first !== $second
            ? $this->priceTable->challengesFor($second)
            : $offers;
    }

    /**
     * Fill in the fields the spec requires and the host left out. v2 requires
     * CAIP-2 network names, so a v1 name such as `base-sepolia` is translated.
     * Use the result for the challenge and for the facilitator, so both see
     * the same offer.
     *
     * @throws InvalidArgumentException When the offer asks for a payment flow other than `authorization`.
     */
    private function completeOffer(PaymentRequired $offer, ServerRequestInterface $request): PaymentRequired
    {
        // Buyers see this before they pay, so an offer must not promise
        // another moment of charging.
        if (($offer->extra['paymentFlow'] ?? 'authorization') !== 'authorization') {
            throw new InvalidArgumentException(sprintf(
                'PaymentEnforcer only has the `authorization` payment flow, which charges after the page. Remove `paymentFlow` from the `extra` of the offer on %s.',
                $offer->network,
            ));
        }

        $isV1 = $this->version === Version::V1;

        return new PaymentRequired(
            scheme: $offer->scheme,
            network: $isV1 ? $offer->network : NetworkRegistry::toCaip2($offer->network),
            amount: $offer->amount,
            asset: $offer->asset,
            payTo: $offer->payTo,
            maxTimeoutSeconds: $offer->maxTimeoutSeconds,
            resource: $offer->resource ?? ($isV1 ? (string) $request->getUri() : null),
            description: $offer->description ?? ($isV1 ? '' : null),
            mimeType: $offer->mimeType,
            extra: $this->extraWithEip712Domain($offer),
            extensions: $offer->extensions,
        );
    }

    /**
     * The offer's `extra`, with the token's EIP-712 domain when it is missing.
     *
     * `scheme_exact_evm.md` requires `extra.name` and `extra.version` for
     * eip3009: clients sign with them, and facilitators refuse a payment
     * whose requirements lack them.
     *
     * Only the registry's own asset is filled in: any other token on the
     * same network has a different domain, and a wrong one is harder to
     * diagnose than a missing one.
     *
     * @return array<string, mixed>
     */
    private function extraWithEip712Domain(PaymentRequired $offer): array
    {
        $extra = $offer->extra;
        $method = JsonReader::stringOrNull($extra, 'assetTransferMethod') ?? Constants::TRANSFER_METHOD_EIP3009;

        if ($offer->scheme !== ExactScheme::NAME || $method !== Constants::TRANSFER_METHOD_EIP3009) {
            return $extra;
        }

        $known = NetworkRegistry::get(NetworkRegistry::toCaip2($offer->network));

        if ($known === null || strcasecmp($known['asset'], $offer->asset) !== 0) {
            return $extra;
        }

        foreach (['name' => $known['eip712Name'], 'version' => $known['eip712Version']] as $field => $default) {
            if (in_array(JsonReader::stringOrNull($extra, $field), [null, ''], true)) {
                $extra[$field] = $default;
            }
        }

        return $extra;
    }

    /**
     * Settle, unless an earlier attempt did. Keep the pending result of an
     * earlier attempt when the new answer does not end it. Answering 402 there
     * would make the buyer pay again for a transaction that may still confirm.
     */
    private function settle(PaymentSignature $signature, PaymentRequired $challenge, UnfinishedPayment $payment, string $resendKey): SettleResult
    {
        $earlier = $payment->settlement;

        if ($earlier?->success === true) {
            return $earlier;
        }

        try {
            $settle = $this->facilitator->settle($signature, $challenge);
        } catch (Throwable $throwable) {
            $this->rememberUnfinished($resendKey, $payment->withLostAnswer());

            throw $throwable;
        }

        return $earlier instanceof SettleResult && ! $settle->concludes($earlier) ? $earlier : $settle;
    }

    private function takeUnfinished(string $resendKey): ?UnfinishedPayment
    {
        $state = $this->pendingPayments?->take($resendKey);

        return $state === null ? null : UnfinishedPayment::fromState($state);
    }

    private function rememberUnfinished(string $resendKey, UnfinishedPayment $payment): void
    {
        $ttl = $payment->keepUntil - time();

        if ($ttl <= 0) {
            return;
        }

        try {
            $this->pendingPayments?->remember($resendKey, $payment->toState(), $ttl);
        } catch (Throwable $throwable) {
            // Must not hide the facilitator's error or the pending answer.
            $this->logger->error('x402: could not store an unfinished payment; the buyer cannot send it again', [
                'exception' => $throwable,
            ]);
        }
    }

    /**
     * Build the 202 Accepted response for an async-settlement in flight.
     * The response of the wrapped handler MUST NOT be sent — the buyer has
     * signed the authorization but the on-chain transfer has not
     * confirmed, so delivering content now defeats x402.
     *
     * The body advertises the tracker so the buyer can poll a
     * host-defined endpoint (or be served via host-side long-polling
     * — out of scope here). The PAYMENT-RESPONSE header carries the
     * pending receipt shape (`success: false`, `tracker: <id>`) for
     * clients that already parse it. Both name the transaction when it is
     * known. The buyer can then check it on chain, and send the same
     * payment again if the host wired a `pendingPayments` store.
     *
     * **A lost 202.** `PaymentResponseCache` never caches this answer.
     * Without a transaction, or without a `pendingPayments` store, a buyer
     * who loses it cannot send the payment again (400). Expose a poll
     * endpoint keyed on `(network, nonce)` for them; the pending row has
     * the tracker.
     */
    private function pendingResponse(SettleResult $settle): ResponseInterface
    {
        $receipt = new PaymentResponse(
            success: false,
            transaction: $settle->transaction,
            network: $settle->network,
            payer: $settle->payer,
            amount: $settle->amount,
            extensions: $settle->extensions,
            tracker: $settle->tracker,
            errorReason: $settle->errorReason,
        );

        $body = ['status' => 'pending', 'tracker' => $settle->tracker ?? ''];

        if ($settle->transaction !== '') {
            $body['transaction'] = $settle->transaction;
        }

        return $this->responseFactory
            ->createResponse(202, 'Accepted')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader($this->version->responseHeader(), $receipt->toHeader())
            ->withBody($this->streamFactory->createStream(json_encode($body, JSON_THROW_ON_ERROR)));
    }

    /**
     * @param  list<PaymentRequired>  $challenges
     */
    private function challenge(array $challenges, string $reason, int $statusCode = 402, ?string $fallbackResource = null): ResponseInterface
    {
        $body = $this->version === Version::V2
            ? $this->buildV2Body($challenges, $reason, $fallbackResource)
            : $this->buildV1Body($challenges, $reason);

        $payload = json_encode($body, JSON_THROW_ON_ERROR);

        $response = $this->responseFactory
            ->createResponse($statusCode, $statusCode === 402 ? 'Payment Required' : 'Bad Request');

        // v1 has NO challenge header — body-only. v2 hoists into PAYMENT-REQUIRED.
        $challengeHeader = $this->version->challengeHeader();
        if ($challengeHeader !== null) {
            $response = $response
                ->withHeader($challengeHeader, base64_encode($payload))
                // Two buyers must not get the same retry token.
                ->withHeader('Cache-Control', 'no-store');
        }

        // v1 ships the challenge in the body; v2 puts it in the header
        // and leaves the body as a server implementation concern.
        if ($this->version === Version::V1) {
            return $response
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream($payload));
        }

        // A refused payment says why without decoding the header.
        return $statusCode === 400
            ? $response
                ->withHeader('Content-Type', 'application/json')
                ->withBody($this->streamFactory->createStream(json_encode(['error' => $reason], JSON_THROW_ON_ERROR)))
            : $response;
    }

    /**
     * @param  list<PaymentRequired>  $challenges
     * @return array<string, mixed>
     */
    private function buildV1Body(array $challenges, string $reason): array
    {
        return [
            'x402Version' => 1,
            'error' => $reason,
            'accepts' => array_map(static fn (PaymentRequired $c): array => $c->toArrayV1(), $challenges),
        ];
    }

    /**
     * v2 hoists `resource` to a single ResourceInfo at the top level (taken
     * from the first challenge that supplies one). Per-entry `resource` /
     * `description` / `mimeType` move out of `accepts[]`.
     *
     * @param  list<PaymentRequired>  $challenges
     * @return array<string, mixed>
     */
    private function buildV2Body(array $challenges, string $reason, ?string $fallbackResource = null): array
    {
        $body = [
            'x402Version' => 2,
            'error' => $reason,
            'accepts' => array_map(static fn (PaymentRequired $c): array => $c->toArrayV2(), $challenges),
            'extensions' => RetryToken::challengeExtension(),
        ];

        // Spec v2 §5.1: `resource: ResourceInfo` is REQUIRED on the challenge
        // envelope. Use the first challenge that carries one; if none do,
        // synthesize from the inbound request URI passed by `process()`.
        foreach ($challenges as $candidate) {
            $resourceInfo = $candidate->resourceInfo();
            if ($resourceInfo !== null) {
                $body['resource'] = $resourceInfo->toArray();

                return $body;
            }
        }

        if ($fallbackResource !== null && $fallbackResource !== '') {
            $body['resource'] = ['url' => $fallbackResource];
        }

        return $body;
    }

    /**
     * The offer this payment is for. With several offers on one network, for
     * example USDC and EURC, the v2 `accepted` echo says which one. Without
     * a full match it is the first one, and `guardOffer()` decides.
     *
     * @param  list<PaymentRequired>  $challenges
     */
    private function matchChallenge(PaymentSignature $signature, array $challenges): PaymentRequired
    {
        $candidates = array_values(array_filter(
            $challenges,
            static fn (PaymentRequired $offer): bool => $offer->scheme === $signature->scheme && $offer->network === $signature->network,
        ));

        foreach ($candidates as $candidate) {
            if ($signature->accepted instanceof PaymentRequired && $this->isSameOffer($candidate, $signature->accepted)) {
                return $candidate;
            }
        }

        return $candidates[0] ?? throw InvalidPaymentException::with(
            ErrorReason::InvalidPaymentRequirements,
            sprintf(
                'No matching challenge for scheme="%s" network="%s".',
                $signature->scheme,
                $signature->network,
            ),
        );
    }

    /**
     * A v2 payment says which offer it accepts. The facilitator gets our offer,
     * so do not depend on it to notice that the buyer accepted another one.
     */
    private function guardOffer(PaymentSignature $signature, PaymentRequired $offer): void
    {
        if ($signature->accepted instanceof PaymentRequired && ! $this->isSameOffer($offer, $signature->accepted)) {
            throw InvalidPaymentException::with(
                ErrorReason::InvalidPaymentRequirements,
                'The accepted offer is not an offer for this page: the amount, asset or payTo is different.',
            );
        }
    }

    private function isSameOffer(PaymentRequired $offer, PaymentRequired $accepted): bool
    {
        return $offer->amount === $accepted->amount
            && strcasecmp($offer->asset, $accepted->asset) === 0
            && strcasecmp($offer->payTo, $accepted->payTo) === 0;
    }

    private function schemeFor(string $name): SchemeContract
    {
        if (! isset($this->schemes[$name])) {
            throw InvalidPaymentException::with(
                ErrorReason::UnsupportedScheme,
                sprintf('Unsupported scheme "%s".', $name),
            );
        }

        return $this->schemes[$name];
    }

    private function guardReplay(SchemeContract $scheme, PaymentSignature $signature, PaymentRequired $offer): void
    {
        // Schemes opt into in-process replay claiming by implementing
        // `ReplayKeyExtractor`. Each scheme reads only payload fields it
        // validates in `verifyShape`, so a caller cannot inject extra
        // payload keys to redirect the claim. Schemes without the
        // interface defer replay protection to the facilitator's
        // on-chain nonce check.
        //
        // 0.3.x carried a BC fallback for custom non-RKE schemes that
        // validated an EIP-3009-shaped payload — that fallback is gone
        // as of 0.4.0. See `internal/spec-0.4-drop-replay-bc-fallback.md`
        // and the 0.3 → 0.4 section of `UPGRADING.md`.
        $key = $scheme instanceof ReplayKeyExtractor ? $scheme->replayKey($signature) : null;

        if ($key === null) {
            $this->logger->debug('x402: no replay key for scheme — deferring to facilitator', [
                'scheme' => $signature->scheme,
                'network' => $signature->network,
            ]);

            return;
        }

        $ttl = max(60, $key['expiresAt'] - time() + 30);

        // A host that offers a longer timeout gets it. The hour is for buyers
        // whose clock is ahead.
        if ($ttl > max(self::MAX_NONCE_TTL_SECONDS, $offer->maxTimeoutSeconds + 3600)) {
            throw InvalidPaymentException::with(
                ErrorReason::InvalidPayload,
                'The payment stays valid for too long. Sign it for the maxTimeoutSeconds of the offer.',
            );
        }

        if (! $this->nonceStore->claim($signature->network, $key['from'], $key['nonce'], $ttl)) {
            throw InvalidPaymentException::with(
                ErrorReason::ReplayAttempt,
                // The server can have crashed during the settlement, so nobody
                // here knows whether the buyer was charged.
                sprintf(
                    'Nonce already used (replay attempt). Payer %s, nonce %s: check on chain whether it was charged before you pay again.',
                    $key['from'],
                    $key['nonce'],
                ),
            );
        }
    }

    private function resolveResource(ServerRequestInterface $request): string
    {
        return InvokeResourceResolver::resolve($this->resourceResolver, $request, self::class);
    }
}
