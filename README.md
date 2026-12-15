# php-x402

[![Latest Version on Packagist](https://img.shields.io/packagist/v/sandermuller/php-x402.svg?style=flat-square)](https://packagist.org/packages/sandermuller/php-x402)
[![GitHub Tests Action Status](https://img.shields.io/github/actions/workflow/status/sandermuller/php-x402/run-tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/sandermuller/php-x402/actions/workflows/run-tests.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/sandermuller/php-x402.svg?style=flat-square)](https://packagist.org/packages/sandermuller/php-x402)
[![License](https://img.shields.io/packagist/l/sandermuller/php-x402.svg?style=flat-square)](LICENSE)

Framework-agnostic PHP implementation of the [x402 payment protocol](https://www.x402.org/).

HTTP 402 stablecoin settlement. Pay-per-request APIs without subscriptions, API keys, or fiat rails. EIP-3009 `transferWithAuthorization` on EVM chains via the Coinbase facilitator (or any compatible facilitator).

> [!NOTE]
> Pre-1.0 (`0.x`). Public surface is feature-complete for v1 of the spec: HTTP / MCP / A2A transports, `exact` + `upto` schemes on EVM, ERC-7710 shape, SVM pass-through, replay protection, response-cache idempotency, and Bazaar discovery. See [`ROADMAP.md`](https://github.com/SanderMuller/php-x402/blob/main/ROADMAP.md) for what's shipped vs. deferred.

## What it does

The server middleware drops a 402 challenge on protected resources, verifies signed payments via a facilitator, runs the inner handler, and settles the payment when the handler succeeded. The client decorator auto-pays 402 responses by signing an EIP-3009 authorization with your operator wallet and retrying. Both pieces are pure PSR-7/15/17/18 + PSR-16/3, so they wire into Slim, Mezzio, raw Symfony, or the Laravel adapter.

## Install

```bash
composer require sandermuller/php-x402
```

Requires PHP `^8.4`. Pulls in PSR-7/15/17/18, PSR-16 cache, PSR-3 logger.

Optional extensions for performance:

- `ext-secp256k1`: ~50× faster signature verification.
- `ext-gmp`: required for BigInteger math in signature recovery.

## Quick start

### Server: gate a resource behind 402

```php
use X402\Facilitator\CoinbaseFacilitator;
use X402\Protocol\PaymentRequired;
use X402\Schemes\Evm\ExactScheme;
use X402\Server\PaymentEnforcer;
use X402\Server\StaticPriceTable;

$priceTable = new StaticPriceTable();
$priceTable->set('/premium', new PaymentRequired(
    scheme: 'exact',
    network: 'eip155:84532',                 // Base Sepolia (testnet)
    amount: '10000',                          // 0.01 USDC (6 decimals)
    asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
    payTo: '0xYourReceivingAddress',
));

$middleware = new PaymentEnforcer(
    priceTable:      $priceTable,
    facilitator:     CoinbaseFacilitator::default($psr18Client, $psr17),
    nonceStore:      $atomicNonceStore,                  // see Replay protection
    schemes:         ['exact' => new ExactScheme()],
    responseFactory: $psr17,
    streamFactory:   $psr17,
    pendingPayments: $pendingPaymentStore,               // see Unfinished payments
);
```

Pipe `$middleware` through any PSR-15 dispatcher.

> [!WARNING]
> A path that is not in the price table is free. The lookup uses the decoded path of the request, and then the path as sent. If your router also serves a page on another path, such as `/premium/` or `/index.php/premium`, that path needs a price too. The safe way is to add the middleware to the paid routes only and to price by route name: pass a `resourceResolver` that returns the name of the matched route.

The default facilitator, `https://x402.org/facilitator`, only settles on testnets. For Base mainnet, use `network: 'eip155:8453'` with `asset: '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'`, and pass the `baseUrl` (and any `defaultHeaders`) of a facilitator that supports it to `CoinbaseFacilitator::default()`.

The server classes speak protocol v2 by default. To serve v1, see [`UPGRADING.md`](https://github.com/SanderMuller/php-x402/blob/main/UPGRADING.md#from-08x-to-090).

An `exact` offer needs the token's EIP-712 domain in `extra`. For USDC on the networks in `NetworkRegistry`, `PaymentEnforcer` adds it. For any other token, set it yourself: `extra: ['name' => '...', 'version' => '...']`, with the values the token contract uses.

### Client: pay automatically on 402

```php
use X402\Client\PayingClient;
use X402\Client\PrivateKeyWallet;

$client = new PayingClient(
    inner:  $psr18Client,                       // Guzzle, Symfony HttpClient, etc.
    wallet: new PrivateKeyWallet($operatorPk),  // or an AwsKmsWallet — see Wallets row in Surface
);

$response = $client->sendRequest($request);     // 402 → sign → retry → 200
```

The client pays the first offer it can sign, up to **$1 per payment** and only in the USDC contracts of `NetworkRegistry`. If no offer fits, it throws `NoPayableOfferException` and signs nothing. Set your own limits with `SpendingLimits`:

```php
use X402\Client\SpendingLimits;

$client = new PayingClient(
    inner:  $psr18Client,
    wallet: $wallet,
    limits: new SpendingLimits(
        maxUsd:   '0.25',                                 // per payment, in USDC
        networks: ['base'],                               // default: every EVM network
        tokens:   ['base' => ['0xToken' => '5000000']],   // other tokens, in their smallest unit
    ),
);
```

`SpendingLimits::none()` pays whatever the server asks. The limits are per payment: they do not cap the total.

`PrivateKeyWallet` is fine for tests and CLI tools. **For production, use `X402\Client\AwsKmsWallet`** (or subclass `X402\Client\KmsWallet` for GCP / Azure / Vault / HSM) so private keys never sit in process memory. The abstract owns DER decoding, EIP-2 low-s normalisation, on-curve validation, and recovery-id derivation; subclasses provide two thin methods. See [`docs/kms.md`](https://github.com/SanderMuller/php-x402/blob/main/docs/kms.md) for wiring + the GCP / Vault sketches.

## Surface

| Layer              | Class                                                              |
|--------------------|--------------------------------------------------------------------|
| Server middleware  | `X402\Server\PaymentEnforcer` (PSR-15)                             |
| Response cache     | `X402\Server\PaymentResponseCache` (PSR-15)                        |
| Price table        | `X402\Server\StaticPriceTable`, `RegexPriceTable`                  |
| Bot detection      | `X402\Server\BotDetector`                                          |
| Idempotency key    | `X402\Server\IdempotencyKeyBuilder` (transport-agnostic)           |
| Client decorator   | `X402\Client\PayingClient` (PSR-18)                                |
| Client signing     | `X402\Client\ChallengeSigner` (any HTTP client), `SpendingLimits`  |
| Facilitator        | `X402\Facilitator\CoinbaseFacilitator`                             |
| Event hooks        | `X402\Facilitator\DispatchingFacilitator` (wraps any FacilitatorClient, fires closures on every outcome) |
| Outcome DTO        | `X402\Facilitator\PaymentOutcome`, `PaymentOutcomeKind` (enum)     |
| Payment history    | `X402\PaymentHistory\PaymentRowBuilder` (flat-row helper)          |
| Webhook primitives | `X402\Webhook\SignatureVerifier`, `WebhookEvent`, `WebhookDedupStore` |
| Schemes (opt-in)   | `X402\Schemes\ReplayKeyExtractor` (per-scheme replay extraction)   |
| Signing            | `X402\Schemes\Evm\AuthorizationSigner`, `Eip712Hasher`             |
| Wallets            | `X402\Client\PrivateKeyWallet`, `HdWallet` (BIP-32), `KmsWallet` (abstract) + `AwsKmsWallet` |
| Verification       | `X402\Schemes\Evm\SignatureVerifier`                               |
| Replay store       | `X402\Replay\NonceStoreContract`, `CallbackNonceStore`             |
| Pending payments   | `X402\Replay\PendingPaymentStoreContract`, `Psr16PendingPaymentStore` |
| Decimal helper     | `X402\Support\PriceParser`                                         |
| Testing helpers    | `X402\Testing\PaymentRequiredBuilder`, `FakeFacilitator`           |
| CLI                | `bin/x402 decode <header>`                                         |

## When the buyer is charged

`PaymentEnforcer` verifies the payment, runs your handler, and settles the payment after that. The buyer gets the content when the settlement succeeded. If your handler throws, or answers with a status of 400 or higher, the buyer gets that answer and is not charged.

- **Do work that cannot be undone after the settlement**, such as sending an order. A settlement can still fail after your handler ran, and the buyer then gets a 402 instead of the content. Use `SettleSucceeded` in [`DispatchingFacilitator`](#event-hooks-and-payment-history) for that work.
- **Make the payment outlive your handler.** Set `maxTimeoutSeconds` of the offer longer than the handler takes. An expired payment cannot be settled.
- **A redirect is charged**, because it can point to the content. Pass `shouldSettle` to decide yourself:

```php
use Psr\Http\Message\ResponseInterface;

$middleware = new PaymentEnforcer(
    // ...
    shouldSettle: static fn (ResponseInterface $response): bool => $response->getStatusCode() < 300,
);
```

The handler can read who pays from the `x402.verify` request attribute, a `VerifyResult`. The receipt is in the `PAYMENT-RESPONSE` header of the response.

## Composing policy

`PaymentEnforcer` accepts an optional `shouldEnforce` predicate that gates the entire pipeline per request. Useful for bot-only payment, IP allowlists, geo policy, or plan-tier exemption:

```php
use Psr\Http\Message\ServerRequestInterface;
use X402\Server\PaymentEnforcer;

$middleware = new PaymentEnforcer(
    // ... priceTable, facilitator, nonceStore, schemes, factories ...
    shouldEnforce: fn (ServerRequestInterface $request): bool
        => str_starts_with($request->getUri()->getPath(), '/api/paid/'),
);
```

Predicate returns `false` → inner handler runs, no challenge / no nonce claim / no facilitator hit. Default (`null`) = always enforce. Compose multiple policies downstream: `fn ($r) => $bot($r) && $geo($r) && $plan($r)`.

`X402\Server\BotDetector` ships a curated list of AI agents / assistants / scrapers / search crawlers (~70 patterns from <https://knownagents.com>) for the bot-only-payment shape:

```php
use X402\Server\BotDetector;

$detector = new BotDetector(extra: ['MyCustomCrawler']);

$middleware = new PaymentEnforcer(
    // ...
    shouldEnforce: static fn (ServerRequestInterface $request): bool
        => $detector->isBot($request->getHeaderLine('User-Agent')),
);
```

Override the default list with `patterns:`, extend it with `extra:`, or pass `patterns: []` to disable detection. Match is case-insensitive substring on the User-Agent.

## Response-cache idempotency

`PaymentResponseCache` is a separate PSR-15 middleware that sits **before** `PaymentEnforcer` in the chain. It caches paid 2xx responses keyed by `(network, from, nonce, signature bytes)` and replays the cached body on duplicates, so a client whose connection drops between facilitator settle and response delivery sees the paid response on retry instead of a 400.

```php
use X402\Server\PaymentResponseCache;
use X402\Server\PaymentResponseCacheOptions;

// Pipeline: PaymentResponseCache → PaymentEnforcer → handler
$pipeline = [
    new PaymentResponseCache(
        $psr16Cache, $psr17, $psr17,
        schemes: ['exact' => new ExactScheme()],
        options: new PaymentResponseCacheOptions(ttl: 3600),
    ),
    $enforcer,
];
```

Same Redis-backed PSR-16 store as the nonce store. TTL should comfortably exceed the nonce TTL so retries past nonce expiry still hit the cache.

## Replay protection

> [!IMPORTANT]
> Replay protection requires an **atomic** "set-if-absent with TTL" store: Redis `SET key value NX EX ttl` or equivalent. Two concurrent requests carrying the same `(network, from, nonce)` MUST resolve to a single winner; anything else lets a settled signature replay.
>
> - `InMemoryNonceStore`: in-process only, single worker.
> - `Psr16NonceStore`: `has() + set()` on PSR-16. **NOT atomic** (PSR-16 has no add-if-absent primitive). Acceptable for tests and single-worker dev only. A small race window allows two workers to both claim the same nonce and both settle.
> - Production: use `LaravelNonceStore` (in [`sandermuller/laravel-x402`](https://github.com/sandermuller/laravel-x402), backed by `Cache::add()`), or implement `NonceStoreContract` against Redis `SETNX EX` directly. Anything else breaks the security contract.

## Unfinished payments

A payment can stop halfway: the facilitator sent the transaction but it is not confirmed yet (`settlement_pending`), the facilitator cannot be reached, or your handler fails. Pass a `pendingPayments` store to `PaymentEnforcer` to let the buyer send **the same payment** again for one hour, or until it expires if it was never sent to settle (`maxTimeoutSeconds`, 60 seconds by default). It continues where it stopped, and the content is delivered once. Your handler can run a second time for it. Solana, Stellar and ERC-7710 payments have no nonce that `PaymentEnforcer` can claim, so for those only the facilitator can refuse a payment that is used twice.

```php
use X402\Replay\Psr16PendingPaymentStore;

$pendingPaymentStore = new Psr16PendingPaymentStore($psr16Cache);   // shared between all workers
```

| What happened | Answer | Same payment sent again |
|---|---|---|
| Settlement pending | 202, with the transaction in the body and in `PAYMENT-RESPONSE` | 200 when the transaction confirmed, 202 while that is not known, 402 when it failed |
| Facilitator failed | The `FacilitatorException` reaches your error handler | Verified or settled again. 400 when that fails and the buyer may already have paid |
| Your handler failed | Its own answer or exception. The buyer is not charged | Verified again, and settled when your handler succeeds |

Without a store, the second attempt is refused as a replay.

Set the timeout of the facilitator's HTTP client longer than a settlement takes. In these cases a buyer can be charged without getting the content, so check the transaction on chain before you refund:

- The facilitator settled after your client gave up. The second attempt gets a 400 with the facilitator's reason, not a 402, so clients do not pay again by themselves. After an earlier 202 it stays a 202, until the hour is over.
- The worker was killed during the settlement. The second attempt gets a 400.
- The connection was lost after the settlement, or the buyer sent the payment again while the first request was still running. The second attempt gets a 400. With [`PaymentResponseCache`](#response-cache-idempotency), the buyer gets the content by sending the payment again when the first request is done.
- Your handler failed after a payment that was pending or unanswered before. The buyer can send the same payment again and is not charged twice, until the hour is over.

`PayingClient` signs a new payment on every call, so do not call it again after a 202, a 5xx or a timeout. To send the same payment again, use `ChallengeSigner` with your own HTTP client:

```php
use Psr\Http\Client\NetworkExceptionInterface;
use X402\Client\ChallengeSigner;

$response = $http->sendRequest($request);

if ($response->getStatusCode() === 402) {
    $signed = (new ChallengeSigner($wallet, $limits))->answer($request, $response);

    $timedOut = false;

    for ($attempt = 0; $attempt < 10; $attempt++) {
        try {
            $response = $http->sendRequest($signed->request);
            $status = $response->getStatusCode();

            // After a timeout, a 400 can mean that the first request still runs.
            if ($status !== 202 && $status < 500 && ! ($status === 400 && $timedOut)) {
                break;
            }
        } catch (NetworkExceptionInterface) {
            // The server may have the payment. Send the same one again.
            $timedOut = true;
        }

        sleep(3);
    }
}
```

## Event hooks and payment history

`DispatchingFacilitator` wraps any `FacilitatorClient` and fires a closure with a `PaymentOutcome` on every verify / settle outcome — `VerifyRejected`, `VerifyError`, `SettleSucceeded`, `SettlePending`, `SettleFailed`, `SettleError`. Adopters wire host-specific event dispatch (Symfony EventDispatcher, log channels, metrics) inside the closure:

```php
use X402\Facilitator\DispatchingFacilitator;
use X402\Facilitator\PaymentOutcome;
use X402\Facilitator\PaymentOutcomeKind;
use X402\PaymentHistory\PaymentRowBuilder;

$facilitator = new DispatchingFacilitator(
    inner: CoinbaseFacilitator::default($psr18Client, $psr17),
    onOutcome: function (PaymentOutcome $outcome, array $context) use ($payments): void {
        $payments->saveByNonce(PaymentRowBuilder::fromOutcome($outcome, $context));   // your own storage
    },
    captureContext: fn (): array => ['user_id' => $request->getAttribute('user')?->id],
);
```

`PaymentRowBuilder::fromOutcome()` returns a flat array matching the laravel-x402 `x402_payments` migration shape. One payment can have several outcomes, for example an error and then a settlement when the buyer sends it again. So keep one row per `nonce`, never replace a settled row, and replace a pending row with a rejected one only when `SettleResult::concludes()` is true. Listener and context-capture exceptions on `*-error` paths are silently swallowed so the original facilitator throwable always propagates to the caller. On the other outcomes they are not: an exception on `SettleSucceeded` keeps the content from a buyer who was charged, so catch your storage errors.

## Framework adapters

- Laravel: [`sandermuller/laravel-x402`](https://github.com/sandermuller/laravel-x402)
- Laravel MCP: [`sandermuller/laravel-x402-mcp`](https://github.com/sandermuller/laravel-x402-mcp)

## Testing

```bash
composer test          # vendor/bin/pest
composer qa            # rector + pint + phpstan (auto-fix variants)
composer ci            # all gates in --dry-run mode (suitable for CI / pre-push)
```

For adopter integration tests, the `X402\Testing` namespace ships:

- `PaymentRequiredBuilder`: fluent USDC-on-Base / Base-Sepolia helpers, atomic-unit conversion via `X402\Support\PriceParser` (since 0.4.1).
- `FakeFacilitator`: canonical test double. Settles locally, configures outcomes via `rejectVerify('reason')` / `failSettle('reason')` mid-test, records every call (signature + challenge + returned `verifyResults()` / `settleResults()`), and ships PHPUnit assertion helpers (`assertVerified`, `assertSettled`, `assertNothingSettled`).

Conformance vectors in `tests/Fixtures/eip712-vectors.json` mirror the upstream Coinbase Go test suite. A hash deviation here is a deviation from the spec.

## Roadmap

See [`ROADMAP.md`](https://github.com/SanderMuller/php-x402/blob/main/ROADMAP.md) for shipped scope and explicit non-goals (Solana client-side signing, Stellar, ERC-7710 redelegation chain hashing, RFC 9421, SIWX).

## Changelog

See [`CHANGELOG.md`](https://github.com/SanderMuller/php-x402/blob/main/CHANGELOG.md). Updated automatically from GitHub release notes.

## Upgrading

See [`UPGRADING.md`](https://github.com/SanderMuller/php-x402/blob/main/UPGRADING.md) for migration notes between minor / major bumps (`0.2.x` → `0.3.0`, `0.3.x` → `0.4.0`, `0.6.x` → `0.7.0`, `0.7.x` → `0.8.0`, `0.8.x` → `0.9.0`).

## Contributing

See [`CONTRIBUTING.md`](https://github.com/SanderMuller/php-x402/blob/main/CONTRIBUTING.md) for boundary rules, the QA bar, the crypto-stub gotcha, and spec-drift policy.

## Security

See [`SECURITY.md`](https://github.com/SanderMuller/php-x402/blob/main/SECURITY.md) for vulnerability reporting.

## License

MIT.
