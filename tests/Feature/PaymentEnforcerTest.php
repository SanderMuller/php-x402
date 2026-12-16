<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Uri;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use X402\Facilitator\FacilitatorClient;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;
use X402\Protocol\Version;
use X402\Replay\InMemoryNonceStore;
use X402\Replay\Psr16NonceStore;
use X402\Schemes\Evm\ExactScheme;
use X402\Schemes\SchemeContract;
use X402\Server\EnforcementPolicy;
use X402\Server\PaymentEnforcer;
use X402\Server\PriceTable;
use X402\Server\RegexPriceTable;
use X402\Server\ResourceResolver;
use X402\Server\StaticPriceTable;
use X402\Testing\FakeFacilitator;
use X402\Tests\Fixtures\ArrayCache;
use X402\Tests\Fixtures\PendingFacilitator;
use X402\Tests\Fixtures\SignedRequest;

final class OkHandler implements RequestHandlerInterface
{
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new PsrResponse(200, ['Content-Type' => 'text/plain'], 'protected resource');
    }
}

final class EnforcerCountingHandler implements RequestHandlerInterface
{
    public int $calls = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        ++$this->calls;

        return new PsrResponse(200, ['Content-Type' => 'text/plain'], 'protected resource');
    }
}

function buildEnforcer(?FacilitatorClient $facilitator = null, Version $version = Version::V1): PaymentEnforcer
{
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );

    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();

    return new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: $facilitator ?? new FakeFacilitator(),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        version: $version,
    );
}

function buildSignedRequest(string $signatureHeader): ServerRequestInterface
{
    $payload = [
        'scheme' => 'exact',
        'network' => 'eip155:8453',
        'payload' => [
            'signature' => '0xdeadbeef',
            'authorization' => [
                'from' => '0xfrom',
                'to' => '0x000000000000000000000000000000000000beef',
                'value' => '10000',
                'validAfter' => time() - 10,
                'validBefore' => time() + 60,
                'nonce' => '0x' . bin2hex(random_bytes(32)),
            ],
        ],
    ];

    $headerValue = base64_encode((string) json_encode($payload));

    return (new ServerRequest('GET', '/premium'))
        ->withHeader($signatureHeader, $headerValue);
}

it('returns 402 when no payment header is present (v1: body-only, no header)', function (): void {
    $response = buildEnforcer()->process(new ServerRequest('GET', '/premium'), new OkHandler());

    expect($response->getStatusCode())->toBe(402);
    // v1 has no challenge header — the spec puts the challenge in the body.
    expect($response->hasHeader('X-PAYMENT'))->toBeFalse();
    expect((string) $response->getBody())->toContain('"x402Version":1');
});

it('passes through when the resource is not priced', function (): void {
    $response = buildEnforcer()->process(new ServerRequest('GET', '/free'), new OkHandler());

    expect($response->getStatusCode())->toBe(200);
});

it('settles and returns the inner response with PAYMENT-RESPONSE on a valid payment', function (): void {
    $response = buildEnforcer()->process(buildSignedRequest('X-PAYMENT'), new OkHandler());

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getHeaderLine('X-PAYMENT-RESPONSE'))->not->toBe('');
});

it('returns 402 when facilitator verify fails', function (): void {
    $response = buildEnforcer((new FakeFacilitator())->rejectVerify())->process(buildSignedRequest('X-PAYMENT'), new OkHandler());

    expect($response->getStatusCode())->toBe(402);
});

it('returns 402 when facilitator settle fails', function (): void {
    $response = buildEnforcer((new FakeFacilitator())->failSettle())->process(buildSignedRequest('X-PAYMENT'), new OkHandler());

    expect($response->getStatusCode())->toBe(402);
});

it('returns 202 Accepted with tracker body when settle returns pending', function (): void {
    $facilitator = new PendingFacilitator(tracker: 'tracker-async-7');
    $response = buildEnforcer($facilitator)->process(buildSignedRequest('X-PAYMENT'), new OkHandler());

    expect($response->getStatusCode())->toBe(202);

    $body = (string) $response->getBody();
    /** @var array{status: string, tracker: string} $decoded */
    $decoded = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBe(['status' => 'pending', 'tracker' => 'tracker-async-7']);

    $headerValue = $response->getHeaderLine('X-PAYMENT-RESPONSE');
    expect($headerValue)->not->toBe('');

    /** @var array{success: bool, transaction: string, tracker: string} $receipt */
    $receipt = json_decode((string) base64_decode($headerValue, true), true, flags: JSON_THROW_ON_ERROR);
    expect($receipt['success'])->toBeFalse()
        ->and($receipt['transaction'])->toBe('')
        ->and($receipt['tracker'])->toBe('tracker-async-7');
});

it('rejects nonce reuse', function (): void {
    $request = buildSignedRequest('X-PAYMENT');
    $enforcer = buildEnforcer();

    $first = $enforcer->process($request, new OkHandler());
    $second = $enforcer->process($request, new OkHandler());

    expect($first->getStatusCode())->toBe(200);
    // Replay → InvalidPaymentException → 400 per spec transport status table.
    expect($second->getStatusCode())->toBe(400);
});

it('uses v2 headers when configured for v2', function (): void {
    $response = buildEnforcer(version: Version::V2)->process(new ServerRequest('GET', '/premium'), new OkHandler());

    expect($response->getStatusCode())->toBe(402)
        ->and($response->hasHeader('PAYMENT-REQUIRED'))
        ->toBeTrue();
});

it('skips the entire pipeline when shouldEnforce returns false', function (): void {
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );

    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $facilitator = new FakeFacilitator();
    $nonceStore = new InMemoryNonceStore();
    $factory = new Psr17Factory();

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: $facilitator,
        nonceStore: $nonceStore,
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        shouldEnforce: static fn (ServerRequestInterface $request): bool => $request->getHeaderLine('User-Agent') !== 'human',
    );

    $response = $enforcer->process(
        (new ServerRequest('GET', '/premium'))->withHeader('User-Agent', 'human'),
        new OkHandler(),
    );

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('protected resource')
        ->and($response->hasHeader('PAYMENT-RESPONSE'))->toBeFalse()
        ->and($facilitator->verifyCalls())->toBe([])
        ->and($facilitator->settleCalls())->toBe([])
        ->and($nonceStore->claim('eip155:8453', '0xfrom', '0xanynonce', 60))->toBeTrue();
});

it('still enforces when shouldEnforce returns true', function (): void {
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );

    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        shouldEnforce: static fn (): bool => true,
    );

    $response = $enforcer->process(new ServerRequest('GET', '/premium'), new OkHandler());

    expect($response->getStatusCode())->toBe(402);
});

it('propagates exceptions thrown by shouldEnforce', function (): void {
    $factory = new Psr17Factory();

    $enforcer = new PaymentEnforcer(
        priceTable: new StaticPriceTable(),
        facilitator: new FakeFacilitator(),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        shouldEnforce: static function (): bool {
            throw new RuntimeException('predicate boom');
        },
    );

    expect(fn () => $enforcer->process(new ServerRequest('GET', '/premium'), new OkHandler()))
        ->toThrow(RuntimeException::class, 'predicate boom');
});

it('builds via PaymentEnforcer::forTesting() with in-process defaults', function (): void {
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $enforcer = PaymentEnforcer::forTesting(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        factory: new Psr17Factory(),
    );

    $response = $enforcer->process(new ServerRequest('GET', '/premium'), new OkHandler());

    expect($response->getStatusCode())->toBe(402);
});

it('still claims the nonce when challenge.extra.assetTransferMethod is non-string (matches ExactScheme normalization)', function (): void {
    // Regression: a non-string assetTransferMethod is normalized to
    // eip3009 by ExactScheme::verifyShape (so settlement still happens),
    // and guardReplay must normalize identically — otherwise a
    // malformed challenge would pass settlement while bypassing the
    // in-process replay gate.
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
        extra: ['assetTransferMethod' => 42], // non-string — normalizes to default
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();
    $store = new InMemoryNonceStore();

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        nonceStore: $store,
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
    );

    $request = buildSignedRequest('PAYMENT-SIGNATURE');
    $payload = json_decode((string) base64_decode($request->getHeaderLine('PAYMENT-SIGNATURE'), true), true);
    /** @var array{payload: array{authorization: array{from: string, nonce: string}}} $payload */
    $from = $payload['payload']['authorization']['from'];
    $nonce = $payload['payload']['authorization']['nonce'];

    $enforcer->process($request, new OkHandler());

    // Slot must be consumed — second claim returns false.
    expect($store->claim('eip155:8453', $from, $nonce, 60))->toBeFalse();
});

it('reaches the facilitator on a valid upto-EVM payment without hitting the in-process nonce store', function (): void {
    // Regression: a previous gate gated only on network=eip155:* +
    // assetTransferMethod=eip3009 (the default), which made `upto`
    // EVM signatures (scheme="upto", no transferMethod set) trip the
    // EIP-3009 path and 400 because their payload uses
    // `uptoAuthorization` instead of `authorization`.
    $challenge = new PaymentRequired(
        scheme: 'upto',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();
    $store = new InMemoryNonceStore();

    $passthroughUpto = new class implements SchemeContract {
        public function name(): string
        {
            return 'upto';
        }

        /**
         * @return list<string>
         */
        public function supportedNetworks(): array
        {
            return ['eip155:8453'];
        }

        public function verifyShape(PaymentSignature $signature, PaymentRequired $challenge): void {}
    };

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        nonceStore: $store,
        schemes: ['upto' => $passthroughUpto],
        responseFactory: $factory,
        streamFactory: $factory,
    );

    $payload = [
        'scheme' => 'upto',
        'network' => 'eip155:8453',
        'payload' => [
            'signature' => '0xdeadbeef',
            'uptoAuthorization' => ['from' => '0xfrom', 'nonce' => '0xnonce'],
        ],
    ];
    $request = (new ServerRequest('GET', '/premium'))
        ->withHeader('PAYMENT-SIGNATURE', base64_encode((string) json_encode($payload)));

    $response = $enforcer->process($request, new OkHandler());

    expect($response->getStatusCode())->toBe(200);
});

it('does not claim on payload.authorization when the challenge declares a non-eip3009 transfer method', function (): void {
    // Regression: a Permit2 / Upto challenge ships `extra.assetTransferMethod`
    // pointing to a non-EIP-3009 path. A caller who packs both a real
    // `permit2Authorization` AND a forged top-level `authorization` block
    // must NOT have the forged (from, nonce) claimed by the in-process
    // store — that would let the attacker vary the dummy nonce per
    // request and replay the real Permit2 signature unbounded.
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
        extra: ['assetTransferMethod' => 'permit2'],
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();
    $store = new InMemoryNonceStore();

    $passthroughScheme = new class implements SchemeContract {
        public function name(): string
        {
            return 'exact';
        }

        /**
         * @return list<string>
         */
        public function supportedNetworks(): array
        {
            return ['eip155:8453'];
        }

        public function verifyShape(PaymentSignature $signature, PaymentRequired $challenge): void {}
    };

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        nonceStore: $store,
        schemes: ['exact' => $passthroughScheme],
        responseFactory: $factory,
        streamFactory: $factory,
    );

    $forgedNonce = '0x' . str_repeat('ab', 32);
    $payload = [
        'scheme' => 'exact',
        'network' => 'eip155:8453',
        'payload' => [
            'signature' => '0xdeadbeef',
            // Real Permit2 path data that the host scheme would validate.
            'permit2Authorization' => ['real' => 'fields'],
            // Forged extra block — must be ignored by the replay gate.
            'authorization' => [
                'from' => '0xattacker',
                'to' => '0x000000000000000000000000000000000000beef',
                'value' => '10000',
                'validAfter' => time() - 10,
                'validBefore' => time() + 60,
                'nonce' => $forgedNonce,
            ],
        ],
    ];
    $request = (new ServerRequest('GET', '/premium'))
        ->withHeader('PAYMENT-SIGNATURE', base64_encode((string) json_encode($payload)));

    $enforcer->process($request, new OkHandler());

    // If the enforcer wrongly claimed on the forged authorization, the
    // store would already have ('eip155:8453', '0xattacker', $forgedNonce).
    // Verify the slot is still free.
    expect($store->claim('eip155:8453', '0xattacker', $forgedNonce, 60))->toBeTrue();
});

it('accepts a ResourceResolver instance and an EnforcementPolicy instance', function (): void {
    $resolver = new class implements ResourceResolver {
        public function __invoke(ServerRequestInterface $request): string
        {
            return '/static-resource';
        }
    };

    $policy = new class implements EnforcementPolicy {
        public function __invoke(ServerRequestInterface $request): bool
        {
            return $request->getHeaderLine('X-Bot') === '1';
        }
    };

    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/static-resource', $challenge);

    $factory = new Psr17Factory();
    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: new FakeFacilitator(),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        resourceResolver: $resolver,
        shouldEnforce: $policy,
    );

    // Bot → enforcement runs → 402 (resolver routes any path to /static-resource)
    $bot = (new ServerRequest('GET', '/anywhere'))->withHeader('X-Bot', '1');
    expect($enforcer->process($bot, new OkHandler())->getStatusCode())->toBe(402);

    // Human → policy returns false → inner handler runs → 200
    $human = new ServerRequest('GET', '/anywhere');
    expect($enforcer->process($human, new OkHandler())->getStatusCode())->toBe(200);
});

it('does NOT claim nonces for custom non-RKE schemes — defers to facilitator (0.4.0 BC removal regression guard)', function (): void {
    // 0.3.x BC fallback (custom scheme named "exact" on eip155:* with
    // assetTransferMethod=eip3009 reading payload.authorization
    // directly) was REMOVED in 0.4.0 — see
    // internal/spec-0.4-drop-replay-bc-fallback.md. Custom schemes
    // that want in-process replay protection now MUST implement
    // X402\Schemes\ReplayKeyExtractor.
    //
    // This test pins the new contract: same setup as the 0.3.x
    // "BC fallback claims nonces" test, but assert (a) the local
    // nonce store is never touched, (b) the request still settles
    // (no in-process gate, defers to facilitator's nonce check),
    // (c) a *second* request with the same signature ALSO reaches
    // the facilitator — proof that the in-process replay block is
    // gone for non-RKE custom schemes.
    $challenge = new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0x000000000000000000000000000000000000beef',
    );
    $priceTable = new StaticPriceTable();
    $priceTable->set('/premium', $challenge);

    $factory = new Psr17Factory();
    $store = new InMemoryNonceStore();
    $facilitator = new FakeFacilitator();

    // Custom scheme that does NOT implement ReplayKeyExtractor.
    // Validates the same EIP-3009 shape ExactScheme does.
    $legacyExact = new class implements SchemeContract {
        public function name(): string
        {
            return 'exact';
        }

        /**
         * @return list<string>
         */
        public function supportedNetworks(): array
        {
            return ['eip155:8453'];
        }

        public function verifyShape(PaymentSignature $signature, PaymentRequired $challenge): void {}
    };

    $enforcer = new PaymentEnforcer(
        priceTable: $priceTable,
        facilitator: $facilitator,
        nonceStore: $store,
        schemes: ['exact' => $legacyExact],
        responseFactory: $factory,
        streamFactory: $factory,
    );

    $request = buildSignedRequest('PAYMENT-SIGNATURE');
    $payload = json_decode((string) base64_decode($request->getHeaderLine('PAYMENT-SIGNATURE'), true), true);
    /** @var array{payload: array{authorization: array{from: string, nonce: string}}} $payload */
    $from = $payload['payload']['authorization']['from'];
    $nonce = $payload['payload']['authorization']['nonce'];

    $first = $enforcer->process($request, new OkHandler());
    $second = $enforcer->process($request, new OkHandler());

    // (a) Local nonce store untouched — slot is still claimable.
    expect($store->claim('eip155:8453', $from, $nonce, 60))->toBeTrue();

    // (b) + (c) Both requests reached verify+settle (facilitator is
    // the only nonce-uniqueness check now for non-RKE schemes). If a
    // future change reintroduces an in-process gate, this fails.
    expect($facilitator->verifyCalls())->toHaveCount(2)
        ->and($facilitator->settleCalls())->toHaveCount(2)
        ->and($first->getStatusCode())->toBe(200)
        ->and($second->getStatusCode())->toBe(200);
});

/**
 * @param  array<string, mixed>  $extra
 */
function usdcOffer(string $network = 'eip155:84532', string $asset = '0x036CbD53842c5426634e7929541eC2318f3dCF7e', array $extra = [], string $scheme = 'exact'): PaymentRequired
{
    return new PaymentRequired(
        scheme: $scheme,
        network: $network,
        amount: '10000',
        asset: $asset,
        payTo: '0x000000000000000000000000000000000000beef',
        maxTimeoutSeconds: 120,
        resource: 'https://example.test/premium',
        description: 'Premium',
        mimeType: 'application/json',
        extra: $extra,
    );
}

/**
 * The single `accepts[]` entry a v1 server offers for `$offer`.
 *
 * @return array<string, mixed>
 */
function offeredEntry(PaymentRequired $offer): array
{
    $response = PaymentEnforcer::forTesting(
        priceTable: new StaticPriceTable(['/premium' => [$offer]]),
        facilitator: new FakeFacilitator(),
        factory: new Psr17Factory(),
        version: Version::V1,
    )->process(new ServerRequest('GET', '/premium'), new OkHandler());

    /** @var array{accepts: list<array<string, mixed>>} $body */
    $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

    return $body['accepts'][0];
}

it('adds the EIP-712 domain of a known asset to an exact offer that omits it', function (string $network, string $asset, string $name): void {
    // scheme_exact_evm.md: `extra.name` and `extra.version` are REQUIRED
    // for eip3009. Facilitators refuse the payment without them
    // (`invalid_exact_evm_missing_eip712_domain`).
    $offer = usdcOffer($network, $asset);

    expect(offeredEntry($offer))->toBe([...$offer->toArrayV1(), 'extra' => ['name' => $name, 'version' => '2']]);
})->with([
    'Base Sepolia' => ['eip155:84532', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', 'USDC'],
    'Base mainnet' => ['eip155:8453', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'USD Coin'],
    'lower-case asset' => ['eip155:84532', '0x036cbd53842c5426634e7929541ec2318f3dcf7e', 'USDC'],
    'v1 network slug' => ['base-sepolia', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', 'USDC'],
]);

it('sends the facilitator the same EIP-712 domain it offered', function (): void {
    $facilitator = new FakeFacilitator();
    $enforcer = PaymentEnforcer::forTesting(
        priceTable: new StaticPriceTable(['/premium' => [usdcOffer('eip155:8453', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913')]]),
        facilitator: $facilitator,
        factory: new Psr17Factory(),
    );

    $response = $enforcer->process(buildSignedRequest('PAYMENT-SIGNATURE'), new OkHandler());

    $domain = ['name' => 'USD Coin', 'version' => '2'];
    expect($response->getStatusCode())->toBe(200)
        ->and($facilitator->verifyCalls()[0]['challenge']->extra)->toBe($domain)
        ->and($facilitator->settleCalls()[0]['challenge']->extra)->toBe($domain);
});

it('refuses an offer with a payment flow it does not have', function (mixed $flow): void {
    // It always charges after the page. A buyer who reads `upfront` expects something else.
    offeredEntry(usdcOffer(extra: ['paymentFlow' => $flow]));
})->with(['upfront', 'escrow', 'unknown' => 'later', 'not a string' => [['upfront']]])
    ->throws(InvalidArgumentException::class, 'PaymentEnforcer only has the `authorization` payment flow');

it('accepts an offer that names the payment flow it has', function (): void {
    expect(offeredEntry(usdcOffer(extra: ['paymentFlow' => 'authorization']))['extra'])->toHaveKey('paymentFlow', 'authorization');
});

it('keeps the EIP-712 fields the host set and adds only the missing one', function (): void {
    expect(offeredEntry(usdcOffer(extra: ['name' => 'Custom', 'version' => '9']))['extra'])->toBe(['name' => 'Custom', 'version' => '9'])
        ->and(offeredEntry(usdcOffer(extra: ['name' => 'Custom', 'foo' => 'bar']))['extra'])->toBe(['name' => 'Custom', 'foo' => 'bar', 'version' => '2'])
        ->and(offeredEntry(usdcOffer(extra: ['name' => '', 'version' => '2']))['extra'])->toBe(['name' => 'USDC', 'version' => '2']);
});

it('does not guess an EIP-712 domain it cannot know', function (PaymentRequired $offer): void {
    expect(offeredEntry($offer))->toBe($offer->toArrayV1());
})->with([
    // Another token on a known network has its own domain; the USDC one would be wrong.
    'unknown asset' => fn (): PaymentRequired => usdcOffer(asset: '0x808456652fdb597867f38412077A9182bf77359F'),
    'unknown network' => fn (): PaymentRequired => usdcOffer('eip155:999999'),
    'permit2 transfer method' => fn (): PaymentRequired => usdcOffer(extra: ['assetTransferMethod' => 'permit2']),
    'other scheme' => fn (): PaymentRequired => usdcOffer(scheme: 'upto'),
]);

it('never charges for a HEAD request and leaves the payment usable for the GET', function (): void {
    $facilitator = new FakeFacilitator();
    $enforcer = buildEnforcer($facilitator, Version::V2);
    $handler = new EnforcerCountingHandler();
    $get = buildSignedRequest('PAYMENT-SIGNATURE');

    $head = $enforcer->process($get->withMethod('HEAD'), $handler);

    expect($head->getStatusCode())->toBe(402)
        ->and($head->hasHeader('PAYMENT-REQUIRED'))->toBeTrue()
        ->and($head->hasHeader('PAYMENT-RESPONSE'))->toBeFalse()
        ->and($facilitator->verifyCalls())->toBe([])
        ->and($facilitator->settleCalls())->toBe([])
        ->and($handler->calls)->toBe(0)
        ->and($enforcer->process($get, $handler)->getStatusCode())->toBe(200);
});

it('answers an unpaid HEAD with the same challenge as a GET', function (): void {
    $enforcer = buildEnforcer(version: Version::V2);
    $get = $enforcer->process(new ServerRequest('GET', '/premium'), new OkHandler());
    $head = $enforcer->process(new ServerRequest('HEAD', '/premium'), new OkHandler());

    $challenge = static fn (ResponseInterface $response): array => array_diff_key(
        (array) json_decode((string) base64_decode($response->getHeaderLine('PAYMENT-REQUIRED'), true), true),
        ['extensions' => true],
    );

    expect($head->getStatusCode())->toBe(402)
        ->and(array_keys($head->getHeaders()))->toBe(array_keys($get->getHeaders()))
        ->and($challenge($head))->toBe($challenge($get));
});

it('serves HEAD on a resource that is free', function (): void {
    expect(buildEnforcer()->process(new ServerRequest('HEAD', '/free'), new OkHandler())->getStatusCode())->toBe(200);
});

it('answers 400 when the payment header is JSON but not an object', function (string $json): void {
    $request = (new ServerRequest('GET', '/premium'))->withHeader('PAYMENT-SIGNATURE', base64_encode($json));

    expect(buildEnforcer(version: Version::V2)->process($request, new OkHandler())->getStatusCode())->toBe(400);
})->with(['"text"', '5', 'null', 'true', 'false', '[]']);

it('keeps a paid response out of shared caches unless the host set its own policy', function (): void {
    $hostPolicy = new class implements RequestHandlerInterface {
        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return new PsrResponse(200, ['Cache-Control' => 'no-store'], 'paid');
        }
    };

    expect(buildEnforcer()->process(buildSignedRequest('X-PAYMENT'), new OkHandler())->getHeaderLine('Cache-Control'))->toBe('private')
        ->and(buildEnforcer()->process(buildSignedRequest('X-PAYMENT'), $hostPolicy)->getHeaderLine('Cache-Control'))->toBe('no-store')
        // Only paid content is touched.
        ->and(buildEnforcer()->process(new ServerRequest('GET', '/free'), new OkHandler())->hasHeader('Cache-Control'))->toBeFalse();
});

it('completes a v1 offer with the resource and description v1 requires', function (): void {
    $facilitator = new FakeFacilitator();
    $enforcer = buildEnforcer($facilitator);
    $uri = 'https://example.test/premium?page=2';

    $response = $enforcer->process(new ServerRequest('GET', $uri), new OkHandler());
    /** @var array{accepts: list<array<string, mixed>>} $body */
    $body = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

    $enforcer->process(buildSignedRequest('X-PAYMENT')->withUri(new Uri($uri)), new OkHandler());

    expect($body['accepts'][0]['resource'])->toBe($uri)
        ->and($body['accepts'][0]['description'])->toBe('')
        // The facilitator must see the offer the buyer saw.
        ->and($facilitator->verifyCalls()[0]['challenge']->resource)->toBe($uri);
});

it('translates a v1 network name on v2 and leaves it alone on v1', function (): void {
    $facilitator = new FakeFacilitator();
    $enforcer = PaymentEnforcer::forTesting(
        priceTable: new StaticPriceTable(['/premium' => [usdcOffer('base', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913')]]),
        facilitator: $facilitator,
        factory: new Psr17Factory(),
    );

    $challenge = $enforcer->process(new ServerRequest('GET', '/premium'), new OkHandler());
    $paid = $enforcer->process(buildSignedRequest('PAYMENT-SIGNATURE'), new OkHandler());

    expect((string) base64_decode($challenge->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('"network":"eip155:8453"')
        ->and($paid->getStatusCode())->toBe(200)
        ->and($facilitator->verifyCalls()[0]['challenge']->network)->toBe('eip155:8453')
        ->and(offeredEntry(usdcOffer('base-sepolia'))['network'])->toBe('base-sepolia');
});

it('does not give a priced resource away through an encoded path', function (PriceTable $prices, string $path): void {
    $enforcer = PaymentEnforcer::forTesting($prices, new FakeFacilitator(), new Psr17Factory());

    expect($enforcer->process(new ServerRequest('GET', $path), new OkHandler())->getStatusCode())->toBe(402);
})->with([
    'static table' => [fn (): PriceTable => new StaticPriceTable(['/premium' => [usdcOffer()]]), '/%70remium'],
    'static table, encoded key' => [fn (): PriceTable => new StaticPriceTable(['/caf%C3%A9' => [usdcOffer()]]), '/caf%C3%A9'],
    'regex table' => [function (): PriceTable {
        $table = new RegexPriceTable();
        $table->add('#^/premium/#', usdcOffer());

        return $table;
    }, '/%70remium/1'],
]);

it('does not sell a page for the price of a broader pattern through an encoded path', function (): void {
    $table = new RegexPriceTable();
    $table->add('#^/premium$#', usdcOffer());
    $table->add('#^/#', usdcOffer(asset: '0x808456652fdb597867f38412077A9182bf77359F'));
    $enforcer = PaymentEnforcer::forTesting($table, new FakeFacilitator(), new Psr17Factory());

    $challenge = $enforcer->process(new ServerRequest('GET', '/%70remium'), new OkHandler());

    expect((string) base64_decode($challenge->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('0x036CbD53842c5426634e7929541eC2318f3dCF7e');
});

it('asks for the price of the exact name that a resourceResolver returns', function (): void {
    // The Laravel adapter has a price table for one name, and it throws on any other.
    $prices = new class implements PriceTable {
        public function challengesFor(string $resource): array
        {
            return $resource === '/caf%C3%A9' ? [usdcOffer()] : throw new LogicException('Unknown: ' . $resource);
        }
    };
    $factory = new Psr17Factory();
    $enforcer = new PaymentEnforcer(
        priceTable: $prices,
        facilitator: new FakeFacilitator(),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        resourceResolver: static fn (): string => '/caf%C3%A9',
    );

    expect($enforcer->process(new ServerRequest('GET', '/caf%C3%A9'), new OkHandler())->getStatusCode())->toBe(402);
});

it('checks the payment against the offer the buyer accepted', function (array $accepted, string $expectedAsset): void {
    $usdc = usdcOffer();
    $eurc = usdcOffer(asset: '0x808456652fdb597867f38412077A9182bf77359F', extra: ['name' => 'EURC', 'version' => '2']);
    $facilitator = new FakeFacilitator();
    $enforcer = PaymentEnforcer::forTesting(new StaticPriceTable(['/premium' => [$usdc, $eurc]]), $facilitator, new Psr17Factory());

    $request = (new ServerRequest('GET', '/premium'))->withHeader('PAYMENT-SIGNATURE', base64_encode(json_encode([
        'x402Version' => 2,
        'accepted' => [...$eurc->toArrayV2(), ...$accepted],
        'payload' => ['signature' => '0xdead', 'authorization' => [
            'from' => '0xf', 'to' => $eurc->payTo, 'value' => '10000', 'validAfter' => '0', 'validBefore' => (string) (time() + 60), 'nonce' => '0x1',
        ]],
    ], JSON_THROW_ON_ERROR)));
    $enforcer->process($request, new OkHandler());

    expect($facilitator->verifyCalls()[0]['challenge']->asset)->toBe($expectedAsset);
})->with([
    'second offer' => [[], '0x808456652fdb597867f38412077A9182bf77359F'],
    'second offer, lower-case asset' => [['asset' => '0x808456652fdb597867f38412077a9182bf77359f'], '0x808456652fdb597867f38412077A9182bf77359F'],
]);

it('refuses a payment for another offer before the facilitator sees it', function (array $accepted, string $value): void {
    $facilitator = new FakeFacilitator();
    $enforcer = PaymentEnforcer::forTesting(new StaticPriceTable(['/premium' => [usdcOffer()]]), $facilitator, new Psr17Factory());
    $request = static fn (array $accepted, string $value): ServerRequestInterface => (new ServerRequest('GET', '/premium'))
        ->withHeader('PAYMENT-SIGNATURE', base64_encode(json_encode([
            'x402Version' => 2,
            'accepted' => [...usdcOffer()->toArrayV2(), ...$accepted],
            'payload' => ['signature' => '0xdead', 'authorization' => [
                'from' => '0xf', 'to' => usdcOffer()->payTo, 'value' => $value, 'validAfter' => '0', 'validBefore' => (string) (time() + 60), 'nonce' => '0x1',
            ]],
        ], JSON_THROW_ON_ERROR)));

    expect($enforcer->process($request($accepted, $value), new OkHandler())->getStatusCode())->toBe(400)
        ->and($facilitator->verifyCalls())->toBe([])
        // The nonce is still free.
        ->and($enforcer->process($request([], '10000'), new OkHandler())->getStatusCode())->toBe(200);
})->with([
    'offer of a cheaper page' => [['amount' => '1'], '1'],
    'signed below the price' => [[], '9999'],
    'invented price' => [['amount' => '1'], '10000'],
    'other receiver' => [['payTo' => '0x00000000000000000000000000000000000000aa'], '10000'],
    'other token' => [['asset' => '0x808456652fdb597867f38412077A9182bf77359F'], '10000'],
]);

it('names a payment that was used before, so it can be found on chain', function (): void {
    $enforcer = lifetimeEnforcer(new FakeFacilitator(), new ArrayCache());
    $enforcer->process(SignedRequest::get(nonce: '0xabc123'), new OkHandler());

    $response = $enforcer->process(SignedRequest::get(nonce: '0xabc123'), new OkHandler());

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getHeaderLine('Content-Type'))->toBe('application/json')
        ->and((string) $response->getBody())->toContain('Payer 0xf, nonce 0xabc123')
        ->and((string) base64_decode($response->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('Payer 0xf, nonce 0xabc123');
});

function lifetimeEnforcer(FakeFacilitator $facilitator, ArrayCache $nonces, int $maxTimeoutSeconds = 60): PaymentEnforcer
{
    $factory = new Psr17Factory();

    return new PaymentEnforcer(
        priceTable: new StaticPriceTable(['/premium' => [new PaymentRequired(
            scheme: 'exact',
            network: 'eip155:84532',
            amount: '10000',
            asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
            payTo: '0x000000000000000000000000000000000000beef',
            maxTimeoutSeconds: $maxTimeoutSeconds,
        )]]),
        facilitator: $facilitator,
        nonceStore: new Psr16NonceStore($nonces),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
    );
}

it('refuses a payment that stays valid longer than a nonce store can remember it', function (int $validBefore): void {
    $facilitator = new FakeFacilitator();
    $nonces = new ArrayCache();

    $response = lifetimeEnforcer($facilitator, $nonces)->process(SignedRequest::get(validBefore: $validBefore), new OkHandler());

    expect($response->getStatusCode())->toBe(400)
        ->and((string) base64_decode($response->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('valid for too long')
        ->and($nonces->store)->toBe([])
        ->and($facilitator->verifyCalls())->toBe([]);
})->with([
    'just over 30 days' => [fn (): int => time() + 30 * 86400 + 5],
    'the year 2286' => [9999999999],
    'the largest integer' => [PHP_INT_MAX],
]);

it('asks no nonce store to remember a payment for more than 30 days', function (): void {
    $nonces = new ArrayCache();

    // The store gets 30 seconds on top of the lifetime of the payment.
    $response = lifetimeEnforcer(new FakeFacilitator(), $nonces)->process(SignedRequest::get(validBefore: time() + 30 * 86400 - 30), new OkHandler());

    expect($response->getStatusCode())->toBe(200)
        ->and($nonces->ttls)->toHaveCount(1)
        ->and($nonces->ttls[0])->toBeLessThanOrEqual(30 * 86400)
        ->and($nonces->ttls[0])->toBeGreaterThan(30 * 86400 - 10);
});

it('accepts the long payment that its own offer asks for, but no longer one', function (): void {
    $enforcer = lifetimeEnforcer(new FakeFacilitator(), new ArrayCache(), maxTimeoutSeconds: 60 * 86400);

    expect($enforcer->process(SignedRequest::get(validBefore: time() + 60 * 86400, nonce: '0x1'), new OkHandler())->getStatusCode())->toBe(200)
        ->and($enforcer->process(SignedRequest::get(validBefore: time() + 61 * 86400, nonce: '0x2'), new OkHandler())->getStatusCode())->toBe(400);
});
