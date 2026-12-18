# Upgrading

## From 0.9.5 to 0.9.6

Coming from 0.9.4 or older? Complete [From 0.9.4 to 0.9.5](#from-094-to-095) first.

### Read `tracker` from the header of a pending 202

When a settlement is pending, the body of the 202 has only `status` and, when known, `transaction`. The tracker is still in the `PAYMENT-RESPONSE` header (`X-PAYMENT-RESPONSE` on protocol v1).

```php
// 0.9.5
$tracker = json_decode((string) $response->getBody(), true)['tracker'];
```

```php
// 0.9.6
$tracker = json_decode(base64_decode($response->getHeaderLine('PAYMENT-RESPONSE')), true)['tracker'];
```

## From 0.9.4 to 0.9.5

Coming from 0.9.3 or older? Complete [From 0.9.3 to 0.9.4](#from-093-to-094) first.

### Remove `paymentFlow` from your offers

`PaymentEnforcer` always charges after the page. It now throws an `InvalidArgumentException` when the `extra` of an offer has another `paymentFlow`, such as `upfront` or `escrow`. Before, it sent that offer to the buyer and still charged after the page.

```php
// 0.9.4
extra: ['name' => 'USDC', 'version' => '2', 'paymentFlow' => 'upfront'],
```

```php
// 0.9.5
extra: ['name' => 'USDC', 'version' => '2'],
```

## From 0.9.3 to 0.9.4

Coming from 0.8.x? Complete [From 0.8.x to 0.9.0](#from-08x-to-090) first.

### `PaymentResponseCache` needs protocol v2

It now caches an answer only when the payment has the random token of the challenge. Protocol v1 has no place for that token. On v1 the middleware does nothing, and a payment that is sent again gets a 400. To keep the cache, [move to v2](#the-server-classes-default-to-protocol-v2).

### Upgrade your clients too

`PayingClient` and `ChallengeSigner` send the token back since 0.9.4. Older versions can still pay. When they send a payment again, they get a 400 instead of the cached answer.

### Keys from `IdempotencyKeyBuilder` need the token

This applies only if you call the builder yourself. The signature is public after the settlement, so add the token, and do not cache without one:

```php
// 0.9.3
$bindingBytes = $signatureField;
```

```php
// 0.9.4
$token = RetryToken::from($signature);

if ($token === null) {
    return null; // Do not cache.
}

$bindingBytes = $signatureField . "\0" . $token;
```

### A failed settlement can answer 400

`PaymentEnforcer` now answers 400 instead of 402 when the settlement failed but the buyer may have been charged. A 402 makes clients pay again. `SettleResult::mayHaveCharged()` tells you the same in your own code.

## From 0.8.x to 0.9.0

### PHP 8.4 is the minimum

0.8.x runs on PHP 8.2 or later. Upgrade PHP before you raise the constraint.

### The buyer is charged after your handler succeeds

`PaymentEnforcer` used to settle the payment and then run your handler. It now verifies the payment, runs your handler, and settles after that. A handler that throws, or that answers with a status of 400 or higher, no longer costs the buyer money.

- **The `x402.settle` request attribute is gone.** The receipt does not exist yet when your handler runs. Read who pays from the new `x402.verify` attribute. Read the transaction from the `PAYMENT-RESPONSE` header of the response, or from `SettleSucceeded` in `DispatchingFacilitator`.
- **Your handler runs before the buyer has paid.** The settlement can still fail, and the buyer then gets a 402 instead of the content. Move work that cannot be undone to `SettleSucceeded`.
- **Your handler can run again** when the buyer sends an unfinished payment a second time.
- **The payment must outlive your handler.** If the handler is slow, raise `maxTimeoutSeconds` of the offer.
- Redirects are charged. Pass `shouldSettle` to change which answers are.

```php
// 0.8.x
$payer = $request->getAttribute('x402.settle')->payer;
```

```php
// 0.9.0
$payer = $request->getAttribute('x402.verify')->payer;
```

### The server classes default to protocol v2

The `version` argument now defaults to `Version::V2` on:

- `PaymentEnforcer` (constructor and `forTesting()`)
- `CoinbaseFacilitator` (constructor and `default()`)
- `PaymentResponseCacheOptions`

If you pass `version` to every one of these that you use, nothing changes. If you pass it to some of them, pass the same value to all: a v1 enforcer with a v2 facilitator client cannot settle a payment.

On v2, the HTTP exchange looks like this:

| | v1 | v2 |
|---|---|---|
| Challenge | JSON body | `PAYMENT-REQUIRED` header, empty body |
| Payment | `X-PAYMENT` | `PAYMENT-SIGNATURE` |
| Receipt | `X-PAYMENT-RESPONSE` | `PAYMENT-RESPONSE` |

A v2 server ignores `X-PAYMENT` and answers 402. `PayingClient` needs no change: it follows the version the server uses.

v2 uses CAIP-2 network names. `PaymentEnforcer` translates the v1 names that `NetworkRegistry` knows, so an offer with `base-sepolia` goes out as `eip155:84532`. Use the CAIP-2 name for every other network. Listeners and payment history then get the CAIP-2 name too: update code that looks for `base-sepolia`.

To stay on v1, set the version everywhere, and use the v1 network name in your offers. v1 facilitators do not accept `eip155:` identifiers:

```php
// 0.9.0, staying on v1
new PaymentRequired(network: 'base-sepolia', /* ... */);
new PaymentEnforcer(/* ... */ version: Version::V1);
CoinbaseFacilitator::default($http, $psr17, version: Version::V1);
new PaymentResponseCacheOptions(version: Version::V1);
```

### Offers now include the fields the spec requires

`PaymentEnforcer` fills these in when you leave them out. Values you set are kept.

- `extra.name` and `extra.version` on `exact` offers, for USDC on the networks in `NetworkRegistry`.
- `resource` (the request URL) and `description` (empty) on v1 offers.

Update tests that compare a whole challenge.

### `validAfter` and `validBefore` are strings

This applies to the payment `PayingClient` sends and to the `authorization` that `AuthorizationSigner::sign()` returns. Code that reads them must accept a decimal string. `JsonReader::int()` and `Eip712Hasher::digest()` accept both forms.

### Signers refuse a private key that is not 32 bytes

`AuthorizationSigner`, `Permit2Signer` and `UptoSigner` throw `InvalidArgumentException`, as `PrivateKeyWallet` already did.

### `PayingClient` has spending limits

By default it pays at most $1 per payment, and only in the USDC contracts of `NetworkRegistry`. It picks the first offer within the limits that it can sign, instead of always the first offer. If there is none, it throws `NoPayableOfferException` (an `X402Exception`) before signing.

```php
// 0.8.x: paid any amount in any token
new PayingClient($http, $wallet);
```

```php
// 0.9.0: raise the maximum, and list every other token you pay with
new PayingClient($http, $wallet, limits: new SpendingLimits(
    maxUsd: '5',
    tokens: ['eip155:8453' => ['0xToken' => '5000000']],
));
```

`SpendingLimits::none()` removes all limits.

### Offers are matched more precisely

- `PaymentEnforcer` looks up the price of an encoded path such as `/%70remium` by its decoded form first. Before, that path was free, or got the price of a broader pattern.
- With several offers on one network, a v2 payment is checked against the offer in its `accepted` field. Before, it was always the first one.

### Pending settlements get a 202

When the facilitator answers `settlement_pending`, `CoinbaseFacilitator::settle()` asks once more and then returns a result with `isPending() === true`. `PaymentEnforcer` answers 202 with the transaction instead of 402. `DispatchingFacilitator` emits `SettlePending` instead of `SettleFailed`, and `PaymentRowBuilder` sets `transaction` on that pending row.

### Let buyers finish a payment

Pass the new `pendingPayments` store, so a buyer can send the same payment again after a pending settlement, a facilitator error or an error in your handler. Without it, the second attempt still gets a 400.

```php
new PaymentEnforcer(
    // ...
    pendingPayments: new Psr16PendingPaymentStore($psr16Cache),
);
```

One payment can then have several outcomes in `DispatchingFacilitator`. If you store them, find the existing row by `nonce` first. See the docblock of `PaymentRowBuilder`.

### HEAD requests are never charged

`PaymentEnforcer` answers HEAD on a priced resource with 402, even when the request carries a payment. The payment stays unused, so the client can send it with a GET.

### Paid responses get `Cache-Control: private`

`PaymentEnforcer` and `PaymentResponseCache` add it when the response has no `Cache-Control`. If your handler sets its own, check that it does not let shared caches store paid content.

### Cache keys no longer use characters PSR-16 reserves

| | 0.8.x | 0.9.0 |
|---|---|---|
| `PaymentResponseCacheOptions::$prefix` and `IdempotencyKeyBuilder::DEFAULT_PREFIX` | `x402:idem:` | `x402_idem_` |
| `Psr16NonceStore` | `x402:nonce:<network>:<from>:<nonce>` | `x402_nonce_<hash>` |

Entries written by 0.8.x are not found after the upgrade. A buyer who retries a payment made just before the deploy gets a 402 instead of the cached response, and can pay a second time.

If you stay on v1, pass `prefix: 'x402:idem:'` to `PaymentResponseCacheOptions` until the old entries expire (one hour by default). If you move to v2, that does not help, because a v2 server ignores the `X-PAYMENT` header. Deploy when few payments come in.

`CallbackNonceStore` keys are unchanged.

## From 0.7.x to 0.8.0

### KMS-backed wallets now ship in core — `X402\Client\KmsWallet` + `AwsKmsWallet`

Previously adopters implemented `X402\Client\Wallet` against their KMS by hand (the AWS reference in `docs/kms.md` was a sketch with placeholder DER + recovery-id helpers). 0.8.0 ships:

- `X402\Client\KmsWallet` — abstract base that owns DER signature decoding, EIP-2 low-s normalisation, on-curve point validation, recovery-id derivation, and `r ‖ s ‖ v` packing. Subclasses provide two thin methods (`fetchPublicKeySpki`, `rawSign`).
- `X402\Client\AwsKmsWallet` — concrete implementation wired to `Aws\Kms\KmsClient`. `aws/aws-sdk-php` lives in `suggest` (opt-in), so adopters on raw private keys / HD / other KMSes don't carry it.
- `X402\Support\Asn1DerDecoder` — strict canonical DER parser (signature + SPKI). Rejects negative ASN.1 integers, over-padded encodings, non-secp256k1 algorithm identifiers, and off-curve points up-front.
- `X402\Schemes\Evm\EcdsaRecovery` — recovery-id brute-force helper (loops `v ∈ {27, 28}` against the expected address).

GCP Cloud KMS / HashiCorp Vault / Azure Key Vault subclasses follow the same `KmsWallet` extension pattern — see `docs/kms.md` for the canonical sketch. Pull requests welcome for first-party implementations once real adoption is in place.

If you wrote a hand-rolled KMS adapter against the 0.7.x contract, the migration is to extend `KmsWallet` instead of implementing `Wallet` directly — the abstract handles the three docs/kms.md rules you previously implemented yourself.

### `SignatureExporter` always emits EIP-2 canonical (low-s) signatures

`PrivateKeyWallet` and `HdWallet` previously relied on simplito's `canonical: true` option to enforce low-s. That option is silently dropped when the wrapper calls `KeyPair::sign($enc=false, $options=['canonical' => true])` due to a quiet arg-swap in `EC::sign` — so high-s signatures slipped through whenever the deterministic nonce landed in the upper half of the curve order.

0.8.0 fixes this in `X402\Schemes\Evm\SignatureExporter::toHex65`: if `s > n/2`, it replaces s with `n - s` and flips the recovery parity. All wallet implementations (PrivateKey / HD / KMS / future subclasses) now produce byte-canonical EIP-2 signatures.

**Adopter impact:** signatures recover to the same address as before, but the exact `s` byte and `v` byte can differ. Two effects:

1. **EVM contracts that enforce EIP-2 (USDC `transferWithAuthorization`, OpenZeppelin's `ECDSA.recover`, …) accept these signatures where they previously rejected them silently.** This is the bug-fix half.
2. **If you pinned wallet output byte-for-byte in your test suite** (`expect($wallet->signDigest(...))->toBe('0x…')`), the expected hex may need to change for half of your fixtures. Re-generate by running the assertion once and copying the new value, or assert recovery + low-s instead of byte-identity.

### Wallet conformance test suite

`tests/Unit/Client/WalletConformanceTest.php` is a dataset-driven suite that every `Wallet` implementation must satisfy: EIP-2 canonical s, deterministic signing (RFC 6979), address-recovery round-trip, v ∈ {27, 28}, signature/address byte shape. New wallet subclasses get a row in the dataset rather than a bespoke test file. Run it locally with `vendor/bin/pest tests/Unit/Client/WalletConformanceTest.php`.

## From 0.6.x to 0.7.0

### `PaymentEnforcer` returns 202 Accepted when settle is pending

0.7.0 adds an async-settlement path: `SettleResult::pending(tracker: …)` signals the facilitator accepted the authorisation but has not yet produced on-chain confirmation. When `PaymentEnforcer` sees a pending result it returns **202 Accepted** with a pending `PAYMENT-RESPONSE` receipt body and **skips the inner handler** — delivering paid content for an unsettled payment defeats x402.

Behaviour is opt-in from the facilitator side: only adopters whose `FacilitatorClient` returns `SettleResult::pending(...)` see the new path. Synchronous facilitators (the bundled `CoinbaseFacilitator`, `FakeFacilitator`) keep emitting `success: true` / `success: false` and the existing 2xx / 402 flow is unchanged.

Two adopter-visible touchpoints if you wire async settlement:

1. **Pipeline order:** `PaymentResponseCache` does not cache 202 responses — the receipt is pending, so replaying it would surface an unsettled payment as paid. The cache short-circuits when `PaymentResponse::isPending()` is true.
2. **Event hooks:** `DispatchingFacilitator` fires a `PaymentOutcomeKind::SettlePending` outcome when the inner facilitator returns a pending result. Adopters writing `match ($outcome->kind) { ... }` should add an arm (or rely on the `default` arm — pre-0.7.0 release notes recommended one for forward-compat).

The webhook primitives that close the loop (`X402\Webhook\SignatureVerifier`, `WebhookEvent`, `WebhookDedupStore`) ship in 0.7.0; the inbound route / dedup-store / Laravel-event dispatch lives downstream in `sandermuller/laravel-x402`.

### `PaymentResponseCache` constructor — optional knobs moved into a `PaymentResponseCacheOptions` DTO

The 10-parameter constructor was unwieldy and adding a further knob was itself a breaking change for positional and named-arg callers. 0.7.0 collapses the six optional parameters (`version`, `ttl`, `prefix`, `logger`, `responseHeadersAllowList`, `resourceResolver`) into a single `PaymentResponseCacheOptions` DTO.

The four required arguments (`cache`, `responseFactory`, `streamFactory`, `schemes`) are unchanged. Only callers that passed any of the six optional knobs need to update.

```diff
 use X402\Server\PaymentResponseCache;
+use X402\Server\PaymentResponseCacheOptions;

 $cache = new PaymentResponseCache(
     cache:           $psr16,
     responseFactory: $psr17,
     streamFactory:   $psr17,
     schemes:         ['exact' => new ExactScheme()],
-    ttl:             7200,
-    prefix:          'app:idem:',
-    logger:          $logger,
+    options: new PaymentResponseCacheOptions(
+        ttl:    7200,
+        prefix: 'app:idem:',
+        logger: $logger,
+    ),
 );
```

Callers passing zero optional knobs (just the four required arguments) need no change. The `DEFAULT_RESPONSE_HEADER_ALLOWLIST` and `PARSED_SIGNATURE_ATTR` constants stay on `PaymentResponseCache`; reference them as before.

## From 0.3.x to 0.4.0

### `PaymentResponseCache` cache-key format changed — purge or accept a one-time miss window

0.4.0 changes the idempotency-cache key derivation in two ways:

1. The serialisation switched from `implode('|', …)` to `json_encode(…)` so caller-supplied scope strings can't collide via embedded delimiters.
2. The PSR-15 cache key now mixes in HTTP method + resolved resource (URI path by default), preventing cross-route replay of cached paid responses.

Both changes invalidate the on-disk format: cached entries written by 0.3.x are unreadable by 0.4.0. Two options on upgrade:

- **Purge the cache** before deploying 0.4.0. Recommended when you can take the operational hit. Adopters using a per-app prefix can `redis-cli del` the namespace.
- **Accept a transient cache-miss window**. Stale 0.3.x entries become invisible; in-flight retries during the deploy that would have hit the old cache fall through to `PaymentEnforcer`. If the original nonce was already claimed, the retry returns 402. Affected users were already at risk on the 0.3.x path; this isn't worse, just different.

For mixed-version rolling deploys against a shared cache, the old/new node pair will not see each other's writes during the rollout window. Plan accordingly — drain in-flight before flipping, or use distinct prefixes per release.

### `PaymentEnforcer` BC fallback for non-`ReplayKeyExtractor` EIP-3009 schemes is removed

> [!CAUTION]
> **Silent security-behavior change.** Custom `SchemeContract`
> implementations that validate an EIP-3009-shaped `payload.authorization`
> on `eip155:*` networks lost their in-process replay protection in
> 0.4.0. Settlements still succeed, so no error surfaces — but the
> nonce store is no longer claimed for those requests, so replay
> protection collapses back to whatever the facilitator enforces.
>
> 0.3.1 logged a `warning`-level deprecation line whenever this path
> fired (`x402: PaymentEnforcer BC fallback in use …`). Grep your
> production logs for `BC fallback in use` before upgrading. Any
> scheme class named there must implement `ReplayKeyExtractor` to
> retain in-process protection.

To migrate a custom scheme:

```diff
+use X402\Schemes\ReplayKeyExtractor;
+
-final class MyExactScheme implements SchemeContract
+final class MyExactScheme implements ReplayKeyExtractor, SchemeContract
 {
     public function verifyShape(PaymentSignature $signature, PaymentRequired $challenge): void
     {
         // …existing JsonReader::string($auth, 'from', …) etc.
     }
+
+    /**
+     * @return array{from: string, nonce: string, expiresAt: int}
+     */
+    public function replayKey(PaymentSignature $signature): array
+    {
+        $auth = JsonReader::array($signature->payload, 'authorization', 'my exact payload');
+
+        return [
+            'from'      => JsonReader::string($auth, 'from', 'my exact authorization'),
+            'nonce'     => JsonReader::string($auth, 'nonce', 'my exact authorization'),
+            'expiresAt' => JsonReader::int($auth, 'validBefore', context: 'my exact authorization'),
+        ];
+    }
 }
```

`replayKey()` MUST mirror the field-reading rules of `verifyShape()` —
in particular, use `JsonReader::string()` (which coerces numeric JSON
to string) rather than `stringOrNull()` so a numeric `nonce` doesn't
silently skip the in-process claim while still settling. See
`X402\Schemes\Evm\ExactScheme::replayKey()` for the canonical EIP-3009
implementation.

Schemes that genuinely defer replay protection to the facilitator's
on-chain nonce check (no `payload.authorization` shape) are
unaffected. Built-in `Evm\ExactScheme`, `Evm\Permit2Scheme`, and
`Upto\UptoEvmScheme` already implement `ReplayKeyExtractor` since
0.3.0 and require no migration.

## From 0.2.x to 0.3.0

### `PaymentResponseCache` constructor now requires a `schemes` map

`PaymentResponseCache` previously derived its cache key from
`PaymentSignature::authorization()` (EIP-3009 only) with no scheme
input. Permit2 / Upto signatures had their nonces claimed by
`PaymentEnforcer` but no matching cache entry, so a dropped-response
retry could not be served idempotently. Numeric JSON `nonce` values
hit the same gap because `authorization()` uses `stringOrNull()` (no
coercion).

The constructor now takes the same `$schemes` map you pass to
`PaymentEnforcer` and uses each scheme's `replayKey()` (when the scheme
implements `ReplayKeyExtractor`) to build the cache key.

```diff
 $cache = new PaymentResponseCache(
     cache:           $psr16,
     responseFactory: $psr17,
     streamFactory:   $psr17,
+    schemes:         ['exact' => new ExactScheme()], // same map as PaymentEnforcer
     ttl:             3600,
 );
```

Pass the same map you wire into `PaymentEnforcer`. Schemes that don't
implement `ReplayKeyExtractor` (`Erc7710Scheme`, Stellar / Svm
`ExactScheme`) are filtered out internally and their requests fall
through to the inner handler — passing the full enforcer map is the
supported path, not a maintenance burden. The cache emits
`debug`-level log lines for each skip path so operators can detect
cache/enforcer drift by enabling debug logging temporarily; `warning`
is avoided because the cache sits on the unauthenticated edge and any
caller can trigger these paths with a malformed header.

### `PaymentResponseCache` no longer caches variant-specific responses

The previous `shouldCache()` accepted any 2xx with a PAYMENT-RESPONSE
header. 0.3.0 also skips:

- Status `206 Partial Content` (range request — replay would serve
  partial bytes to a full-body retry)
- Responses with `Content-Encoding`, `Content-Range`, `Accept-Ranges`,
  or `Vary` headers (content-negotiated representations — the cache
  key binds the signed authorization but not request `Range` /
  `Accept-Encoding` / negotiation inputs, so replaying a gzipped
  response to a non-gzip retry would corrupt the response)

Paid endpoints serving compressed / range / negotiated content keep
working — they just bypass the idempotent-replay cache. If a host
needs caching on these paths, they need a custom keying strategy that
includes the negotiation inputs (out of scope for this middleware).

### `PaymentResponseCache` snapshot strips request-tied response headers

Stored snapshots no longer include `Set-Cookie`, `Authorization`,
`Proxy-Authorization`, `Www-Authenticate`, or `Cookie` regardless of
allow-list. The hard-block also runs on the read path (`rebuild()`),
so any pre-0.3.0 snapshots in your persistent PSR-16 store get
sanitised on first hit after upgrade — no manual cache purge needed.

The default response-header allow-list is:

```
Content-Type, Content-Language, Content-Length, Content-Disposition,
Cache-Control, ETag, Last-Modified, Location,
X-PAYMENT-RESPONSE, PAYMENT-RESPONSE
```

Override via the `responseHeadersAllowList` constructor arg to keep
app-specific headers (e.g. CORS, custom `X-Request-Id`); the
hard-block list is enforced regardless.

### `SchemeContract` is now optionally extended by `ReplayKeyExtractor`

`X402\Schemes\ReplayKeyExtractor` is a new optional capability
interface. Schemes that opt in surface their `(from, nonce, expiresAt)`
triple for in-process replay claiming.

> [!IMPORTANT]
> **Custom `SchemeContract` implementations that validate an
> EIP-3009-shaped `payload.authorization` on `eip155:*` networks**
> got in-process replay protection in 0.3.x via a BC fallback in
> `PaymentEnforcer::guardReplay()`. **That fallback is removed in
> 0.4.0** — see the [0.3.x → 0.4.0 section](#from-03x-to-040) above
> for the migration diff. If you operate a custom EIP-3009-shaped
> scheme, plan the `ReplayKeyExtractor` migration before upgrading
> past 0.3.x.

If you want in-process replay protection for a custom scheme, add
`implements ReplayKeyExtractor` and a `replayKey()` method. The
extractor MUST mirror the validation rules of your `verifyShape()` —
in particular, use `JsonReader::string()` (which coerces numeric JSON
to string) rather than `stringOrNull()` so a numeric `nonce` doesn't
silently skip the in-process claim while still settling.

Schemes that genuinely defer replay protection to the facilitator's
on-chain nonce check (no `payload.authorization` shape, or chains
where on-chain sequence is the source of truth) keep working without
implementing `ReplayKeyExtractor` — they're outside the migration
scope.

### Built-in atomic `CallbackNonceStore`

`X402\Replay\CallbackNonceStore` is new — a closure-injected adapter
for any Redis-compatible client. Use this for production replay
protection instead of `Psr16NonceStore` (which cannot satisfy the
`NonceStoreContract` atomicity claim — see `0.2.1` notes).

```php
$redis = new \Redis();
$redis->connect('127.0.0.1', 6379);

$store = new CallbackNonceStore(
    static fn (string $key, int $ttl): bool
        => (bool) $redis->set($key, '1', ['NX', 'EX' => $ttl]),
);
```
