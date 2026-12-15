<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use X402\Client\PayingClient;
use X402\Client\PrivateKeyWallet;
use X402\Facilitator\CoinbaseFacilitator;
use X402\Protocol\PaymentRequired;
use X402\Replay\InMemoryNonceStore;
use X402\Schemes\Evm\Eip712Hasher;
use X402\Schemes\Evm\ExactScheme;
use X402\Schemes\Evm\SignatureVerifier;
use X402\Server\PaymentEnforcer;
use X402\Server\StaticPriceTable;

/**
 * Accepts every payment and keeps the decoded request bodies by path.
 */
final class RecordingFacilitatorHttp implements ClientInterface
{
    /** @var array<string, array<string, mixed>> */
    public array $bodies = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        /** @var array<string, mixed> $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->bodies[basename($request->getUri()->getPath())] = $body;

        return new Response(200, [], '{"isValid":true,"success":true,"transaction":"0xtx","network":"eip155:84532","payer":"0xpayer"}');
    }
}

/**
 * The README server, on its defaults, reachable as a PSR-18 client.
 */
final readonly class DefaultServer implements ClientInterface, RequestHandlerInterface
{
    private PaymentEnforcer $enforcer;

    public function __construct(ClientInterface $facilitatorHttp)
    {
        $factory = new Psr17Factory();

        $this->enforcer = new PaymentEnforcer(
            priceTable: new StaticPriceTable(['/premium' => [new PaymentRequired(
                scheme: 'exact',
                network: 'eip155:84532',
                amount: '10000',
                asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
                payTo: '0x000000000000000000000000000000000000beef',
            )]]),
            facilitator: CoinbaseFacilitator::default($facilitatorHttp, $factory),
            nonceStore: new InMemoryNonceStore(),
            schemes: ['exact' => new ExactScheme()],
            responseFactory: $factory,
            streamFactory: $factory,
        );
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        return $this->enforcer->process(
            new ServerRequest($request->getMethod(), $request->getUri(), $request->getHeaders()),
            $this,
        );
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, [], 'paid content');
    }
}

it('pays the README server with the README client and sends the facilitator a spec-shaped v2 body', function (): void {
    $http = new RecordingFacilitatorHttp();
    $wallet = new PrivateKeyWallet('0x' . str_repeat('b', 64));

    $response = (new PayingClient(new DefaultServer($http), $wallet))
        ->sendRequest(new Request('GET', 'https://example.test/premium'));

    expect($response->getStatusCode())->toBe(200)
        ->and((string) $response->getBody())->toBe('paid content')
        ->and($response->hasHeader('PAYMENT-RESPONSE'))->toBeTrue()
        ->and($http->bodies)->toHaveKeys(['verify', 'settle']);

    /** @var array{x402Version: int, paymentPayload: array{x402Version: int, accepted: array<string, mixed>, payload: array{signature: string, authorization: array{from: string, to: string, value: string, validAfter: int|string, validBefore: int|string, nonce: string}}}, paymentRequirements: array<string, mixed>} $body */
    $body = $http->bodies['verify'];
    $authorization = $body['paymentPayload']['payload']['authorization'];

    expect($body['x402Version'])->toBe(2)
        ->and($body['paymentPayload']['x402Version'])->toBe(2)
        ->and($body['paymentPayload']['accepted'])->toBe($body['paymentRequirements'])
        ->and($body['paymentRequirements']['extra'])->toBe(['name' => 'USDC', 'version' => '2'])
        // Spec v2 §5.2.2: both timestamps are strings. Facilitators refuse numbers.
        ->and($authorization['validAfter'])->toBeString()->toMatch('/^\d+$/')
        ->and($authorization['validBefore'])->toBeString()->toMatch('/^\d+$/');

    // The signature covers exactly the values on the wire.
    $digest = (new Eip712Hasher())->digest(
        ['name' => 'USDC', 'version' => '2', 'chainId' => 84532, 'verifyingContract' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e'],
        [...$authorization, 'validAfter' => (int) $authorization['validAfter'], 'validBefore' => (int) $authorization['validBefore']],
    );
    $signer = (new SignatureVerifier())->recover($digest, $body['paymentPayload']['payload']['signature']);

    expect(strtolower($signer))->toBe(strtolower($wallet->address()));
});

it('accepts a v2 payment that carries scheme and network only inside accepted', function (): void {
    // Spec v2 §5.2.2 has no top-level `scheme` / `network`. This is the
    // envelope the reference client (@x402/fetch) sends.
    $http = new RecordingFacilitatorHttp();
    $envelope = [
        'x402Version' => 2,
        'resource' => ['url' => 'https://example.test/premium'],
        'accepted' => [
            'scheme' => 'exact',
            'network' => 'eip155:84532',
            'amount' => '10000',
            'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
            'payTo' => '0x000000000000000000000000000000000000beef',
            'maxTimeoutSeconds' => 60,
            'extra' => ['name' => 'USDC', 'version' => '2'],
        ],
        'payload' => [
            'signature' => '0xdeadbeef',
            'authorization' => [
                'from' => '0xfrom',
                'to' => '0x000000000000000000000000000000000000beef',
                'value' => '10000',
                'validAfter' => (string) (time() - 10),
                'validBefore' => (string) (time() + 60),
                'nonce' => '0x' . str_repeat('ab', 32),
            ],
        ],
    ];

    $response = (new DefaultServer($http))->sendRequest(new Request('GET', 'https://example.test/premium', [
        'PAYMENT-SIGNATURE' => base64_encode(json_encode($envelope, JSON_THROW_ON_ERROR)),
    ]));

    expect($response->getStatusCode())->toBe(200)
        ->and($http->bodies)->toHaveKey('settle');
});
