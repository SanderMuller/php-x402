<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\NoSeekStream;
use GuzzleHttp\Psr7\Utils;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\AbstractLogger;
use X402\Client\ChallengeSigner;
use X402\Client\PrivateKeyWallet;
use X402\Facilitator\CoinbaseFacilitator;
use X402\Facilitator\VerifyResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;
use X402\Replay\InMemoryNonceStore;
use X402\Replay\InMemoryPendingPaymentStore;
use X402\Schemes\Evm\ExactScheme;
use X402\Server\PaymentEnforcer;
use X402\Server\PaymentResponseCache;
use X402\Server\PaymentResponseCacheOptions;
use X402\Server\StaticPriceTable;
use X402\Tests\Fixtures\ArrayCache;
use X402\Tests\Fixtures\FacilitatorAnswer;
use X402\Tests\Fixtures\SignedRequest;

/**
 * The facilitator and the page in one, so a test can read the order in which
 * they ran. The page gives its answers in turn, the last one again and again.
 */
final class PaidPage implements ClientInterface, RequestHandlerInterface
{
    /** @var list<string> */
    public array $log = [];

    /** @var list<mixed> */
    public array $verifications = [];

    /**
     * @param  list<Response|Throwable>  $answers
     * @param  list<string>  $settle
     */
    public function __construct(private array $answers, private array $settle = [FacilitatorAnswer::SETTLED_TX]) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->log[] = 'page';
        $this->verifications[] = $request->getAttribute('x402.verify');
        $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];

        return $answer instanceof Throwable ? throw $answer : $answer;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $endpoint = basename($request->getUri()->getPath());
        $this->log[] = $endpoint;

        return new Response(200, [], $endpoint === 'verify'
            ? FacilitatorAnswer::VERIFIED
            : array_shift($this->settle) ?? throw new RuntimeException('Unexpected settlement'));
    }
}

final readonly class EnforcedPage implements RequestHandlerInterface
{
    public function __construct(private PaymentEnforcer $enforcer, private PaidPage $page) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->enforcer->process($request, $this->page);
    }
}

function paidPageEnforcer(PaidPage $page, bool $withStore = true, ?Closure $shouldSettle = null): PaymentEnforcer
{
    $factory = new Psr17Factory();

    return new PaymentEnforcer(
        priceTable: new StaticPriceTable(['/premium' => [
            new PaymentRequired('exact', 'eip155:84532', '10000', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', '0x000000000000000000000000000000000000beef'),
        ]]),
        facilitator: CoinbaseFacilitator::default($page, $factory),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        pendingPayments: $withStore ? new InMemoryPendingPaymentStore() : null,
        shouldSettle: $shouldSettle,
    );
}

it('charges after the page ran', function (): void {
    $page = new PaidPage([new Response(200, [], 'paid content')]);
    $response = paidPageEnforcer($page)->process(SignedRequest::get(), $page);

    expect($page->log)->toBe(['verify', 'page', 'settle'])
        ->and((string) $response->getBody())->toBe('paid content')
        ->and($response->hasHeader('PAYMENT-RESPONSE'))->toBeTrue();
});

it('does not charge for a page that answers with an error', function (int $status): void {
    $page = new PaidPage([new Response($status, [], 'sorry')]);
    $response = paidPageEnforcer($page)->process(SignedRequest::get(), $page);

    expect($page->log)->toBe(['verify', 'page'])
        ->and($response->getStatusCode())->toBe($status)
        ->and((string) $response->getBody())->toBe('sorry')
        ->and($response->hasHeader('PAYMENT-RESPONSE'))->toBeFalse()
        // A shared cache must not answer other buyers with this error.
        ->and($response->getHeaderLine('Cache-Control'))->toBe('private');
})->with([400, 404, 422, 500]);

it('charges for a redirect, which can point to the paid content', function (): void {
    $page = new PaidPage([new Response(302, ['Location' => 'https://cdn.test/signed'])]);

    expect(paidPageEnforcer($page)->process(SignedRequest::get(), $page)->getStatusCode())->toBe(302)
        ->and($page->log)->toBe(['verify', 'page', 'settle']);
});

it('lets the host decide which answers cost money', function (): void {
    $page = new PaidPage([new Response(302, ['Location' => '/login'])]);
    $enforcer = paidPageEnforcer($page, shouldSettle: static fn (ResponseInterface $response): bool => $response->getStatusCode() < 300);

    expect($enforcer->process(SignedRequest::get(), $page)->getStatusCode())->toBe(302)
        ->and($page->log)->toBe(['verify', 'page']);
});

it('accepts the same payment again after the page failed', function (Response|Throwable $failure): void {
    $page = new PaidPage([$failure, new Response(200, [], 'paid content')]);
    $enforcer = paidPageEnforcer($page);
    $request = SignedRequest::get();

    try {
        $enforcer->process($request, $page);
    } catch (LogicException $logicException) {
        // The host still sees the exception of its own page.
        expect($logicException)->toBe($failure);
    }

    expect($page->log)->toBe(['verify', 'page'])
        ->and((string) $enforcer->process($request, $page)->getBody())->toBe('paid content')
        ->and($page->log)->toBe(['verify', 'page', 'verify', 'page', 'settle'])
        ->and($enforcer->process($request, $page)->getStatusCode())->toBe(400);
})->with([
    'with an answer' => [new Response(500)],
    'with an exception' => [new LogicException('page is broken')],
]);

it('refuses the same payment after the page failed when there is no store', function (): void {
    $page = new PaidPage([new Response(500)]);
    $enforcer = paidPageEnforcer($page, withStore: false);
    $request = SignedRequest::get();

    expect($enforcer->process($request, $page)->getStatusCode())->toBe(500)
        ->and($enforcer->process($request, $page)->getStatusCode())->toBe(400)
        ->and($page->log)->toBe(['verify', 'page']);
});

it('keeps the content back when the settlement fails after the page ran', function (): void {
    $page = new PaidPage([new Response(200, ['Set-Cookie' => 'a=b', 'Location' => '/secret'], 'paid content')], [FacilitatorAnswer::NONCE_USED]);
    $response = paidPageEnforcer($page)->process(SignedRequest::get(), $page);

    expect($response->getStatusCode())->toBe(402)
        ->and((string) $response->getBody())->toBe('')
        ->and(array_keys($response->getHeaders()))->toBe(['PAYMENT-REQUIRED', 'Cache-Control']);
});

it('does not run the page again while the settlement is pending', function (): void {
    $sent = FacilitatorAnswer::SENT_TX;
    // CoinbaseFacilitator asks twice before it reports a settlement as pending.
    $page = new PaidPage([new Response(200, [], 'paid content')], [$sent, $sent, $sent, $sent, FacilitatorAnswer::SETTLED_TX]);
    $enforcer = paidPageEnforcer($page);
    $request = SignedRequest::get();

    $statuses = array_map(fn (): int => $enforcer->process($request, $page)->getStatusCode(), range(1, 3));

    expect($statuses)->toBe([202, 202, 200])
        ->and($page->log)->toBe(['verify', 'page', 'settle', 'settle', 'settle', 'settle', 'settle', 'page']);
});

it('keeps a payment that was charged when the page fails later', function (Response|Throwable $failure): void {
    $settled = '{"success":true,"transaction":"0xabc","network":"eip155:84532","payer":"0xf","amount":"9000","extensions":{"a":{"b":1}}}';
    $page = new PaidPage(
        [new Response(200, [], 'paid content'), $failure, new Response(200, [], 'paid content')],
        [FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, $settled],
    );
    $enforcer = paidPageEnforcer($page);
    $request = SignedRequest::get();
    $enforcer->process($request, $page);

    try {
        // The buyer paid, so the failed page says so too.
        expect($enforcer->process($request, $page)->hasHeader('PAYMENT-RESPONSE'))->toBeTrue();
    } catch (LogicException $logicException) {
        expect($logicException)->toBe($failure);
    }

    $page->log = [];
    $response = $enforcer->process($request, $page);

    expect((string) $response->getBody())->toBe('paid content')
        ->and($page->log)->toBe(['page'])
        ->and(json_decode((string) base64_decode($response->getHeaderLine('PAYMENT-RESPONSE'), true), true))->toBe([
            'success' => true,
            'transaction' => '0xabc',
            'network' => 'eip155:84532',
            'payer' => '0xf',
            'amount' => '9000',
            'extensions' => ['a' => ['b' => 1]],
        ])
        ->and($enforcer->process($request, $page)->getStatusCode())->toBe(400);
})->with([
    'with an answer' => [new Response(500)],
    'with an exception' => [new LogicException('page is broken')],
]);

it('tells the page who pays, also when the payment is sent again', function (): void {
    $page = new PaidPage([new Response(200)], [FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]);
    $enforcer = paidPageEnforcer($page);
    $request = SignedRequest::get();

    $enforcer->process($request, $page);
    $enforcer->process($request, $page);

    expect($page->verifications)->toEqual([new VerifyResult(true, payer: '0xf'), new VerifyResult(true, payer: '0xf')]);
});

it('keeps a charged payment while shouldSettle does not accept the page', function (Closure $shouldSettle): void {
    $page = new PaidPage(
        [new Response(200, [], 'paid content'), new Response(200, [], 'try again'), new Response(200, [], 'paid content')],
        [FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX],
    );
    $enforcer = paidPageEnforcer($page, shouldSettle: $shouldSettle);
    $request = SignedRequest::get();
    $enforcer->process($request, $page);

    try {
        $enforcer->process($request, $page);
    } catch (LogicException) {
        // A broken shouldSettle must not cost the buyer the payment either.
    }

    expect((string) $enforcer->process($request, $page)->getBody())->toBe('paid content');
})->with([
    'returns false' => [static fn (ResponseInterface $response): bool => (string) $response->getBody() === 'paid content'],
    'throws' => [static fn (ResponseInterface $response): bool => (string) $response->getBody() === 'paid content' ? true : throw new LogicException('broken')],
]);

it('does not let PaymentResponseCache keep a page that shouldSettle refused', function (): void {
    $factory = new Psr17Factory();
    $page = new PaidPage(
        [new Response(200, [], 'paid content'), new Response(200, [], 'try again'), new Response(200, [], 'paid content')],
        [FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX],
    );
    $enforcer = paidPageEnforcer($page, shouldSettle: static fn (ResponseInterface $response): bool => (string) $response->getBody() === 'paid content');
    $cache = new PaymentResponseCache(new ArrayCache(), $factory, $factory, ['exact' => new ExactScheme()]);
    $inner = new EnforcedPage($enforcer, $page);
    $request = SignedRequest::get();

    $bodies = array_map(fn (): string => (string) $cache->process($request, $inner)->getBody(), range(1, 4));

    expect(array_slice($bodies, 1))->toBe(['try again', 'paid content', 'paid content']);
});

it('gives a charged buyer the page when PaymentResponseCache cannot keep it', function (ArrayCache $cache, string|StreamInterface $body, string $message): void {
    $factory = new Psr17Factory();
    $page = new PaidPage([new Response(200, [], $body)]);
    $logger = new class extends AbstractLogger {
        /** @var list<string> */
        public array $messages = [];

        public function log($level, Stringable|string $message, array $context = []): void
        {
            $this->messages[] = (is_string($level) ? $level : '') . ': ' . $message;
        }
    };
    $middleware = new PaymentResponseCache($cache, $factory, $factory, ['exact' => new ExactScheme()], new PaymentResponseCacheOptions(logger: $logger));

    $response = $middleware->process(SignedRequest::get(), new EnforcedPage(paidPageEnforcer($page), $page));

    expect($page->log)->toBe(['verify', 'page', 'settle'])
        ->and($response->getStatusCode())->toBe(200)
        ->and($response->hasHeader('PAYMENT-RESPONSE'))->toBeTrue()
        // An emitter reads from the current position.
        ->and($response->getBody()->getContents())->toBe('paid content')
        ->and($logger->messages)->toHaveCount(1)
        ->and($logger->messages[0])->toContain($message);
})->with([
    'the write throws' => [
        function (): ArrayCache {
            $cache = new ArrayCache();
            $cache->writeFailure = new RuntimeException('Connection refused');

            return $cache;
        },
        'paid content',
        'error: x402: could not cache a paid response',
    ],
    'the write is refused' => [
        function (): ArrayCache {
            $cache = new ArrayCache();
            $cache->acceptsWrites = false;

            return $cache;
        },
        'paid content',
        'error: x402: could not cache a paid response',
    ],
    'the body can be read only once' => [
        fn (): ArrayCache => new ArrayCache(),
        fn (): NoSeekStream => new NoSeekStream(Utils::streamFor('paid content')),
        'warning: x402: paid response not cached',
    ],
]);

it('caches a paid page only when it fits in memory', function (string $memoryLimit, float $partOfFreeMemory, bool $isCached): void {
    $factory = new Psr17Factory();
    $cache = new ArrayCache();
    $limitBefore = ini_get('memory_limit');
    ini_set('memory_limit', $memoryLimit);

    try {
        // Reports a size, but takes no memory. PHP cannot catch an error for too little memory.
        $size = (int) ((2 ** 30 - memory_get_usage(true)) * $partOfFreeMemory);
        $page = new PaidPage([new Response(200, [], FnStream::decorate(Utils::streamFor('paid content'), ['getSize' => static fn (): int => $size]))]);
        $middleware = new PaymentResponseCache($cache, $factory, $factory, ['exact' => new ExactScheme()]);

        $response = $middleware->process(SignedRequest::get(), new EnforcedPage(paidPageEnforcer($page), $page));
    } finally {
        ini_set('memory_limit', $limitBefore);
    }

    expect($page->log)->toBe(['verify', 'page', 'settle'])
        ->and($response->getBody()->getContents())->toBe('paid content')
        ->and($cache->store)->toHaveCount($isCached ? 1 : 0);
})->with([
    'fits eight times' => ['1G', 1 / 9, true],
    'fits seven times' => ['1G', 1 / 7, false],
    'no memory limit' => ['-1', 100.0, true],
]);

/**
 * The settlement publishes the signed authorization and its signature on chain.
 * The offer is public too. So everybody can build the buyer's payment again,
 * except for the retry token.
 */
function rebuiltFromChain(PaymentSignature $payment, RequestHandlerInterface $server, bool $withOwnToken): ServerRequest
{
    [$own] = buyerPayment($server);

    $rebuilt = new PaymentSignature(
        scheme: $payment->scheme,
        network: $payment->network,
        payload: $payment->payload,
        x402Version: 2,
        accepted: $payment->accepted,
        extensions: $withOwnToken ? $own->extensions : null,
        acceptedAsSent: $payment->acceptedAsSent,
    );

    return new ServerRequest('GET', '/premium', ['PAYMENT-SIGNATURE' => $rebuilt->toHeader()]);
}

/**
 * @return array{PaymentSignature, ServerRequest} The payment of a buyer that signs a fresh challenge.
 */
function buyerPayment(RequestHandlerInterface $server): array
{
    $request = new ServerRequest('GET', '/premium');
    $retry = (new ChallengeSigner(new PrivateKeyWallet('0x' . str_repeat('b', 64))))->answer($request, $server->handle($request));

    return [$retry->signature, new ServerRequest('GET', '/premium', $retry->request->getHeaders())];
}

it('gives the paid page again to the buyer only', function (bool $withOwnToken): void {
    $factory = new Psr17Factory();
    $page = new PaidPage([new Response(200, [], 'paid content')]);
    $enforced = new EnforcedPage(paidPageEnforcer($page), $page);
    $middleware = new PaymentResponseCache(new ArrayCache(), $factory, $factory, ['exact' => new ExactScheme()]);
    $send = static fn (ServerRequest $request): ResponseInterface => $middleware->process($request, $enforced);

    [$payment, $request] = buyerPayment($enforced);
    $first = $send($request);
    $other = $send(rebuiltFromChain($payment, $enforced, $withOwnToken));
    $again = $send($request);

    expect((string) $first->getBody())->toBe('paid content')
        ->and($other->getStatusCode())->toBe(400)
        ->and((string) $other->getBody())->not->toContain('paid content')
        ->and($again->getStatusCode())->toBe(200)
        ->and((string) $again->getBody())->toBe('paid content')
        ->and($page->log)->toBe(['verify', 'page', 'settle']);
})->with(['without a token' => [false], 'with a token of another challenge' => [true]]);

it('finishes a pending payment for the buyer only', function (bool $withOwnToken): void {
    $page = new PaidPage([new Response(200, [], 'paid content')], [FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]);
    $enforced = new EnforcedPage(paidPageEnforcer($page), $page);

    [$payment, $request] = buyerPayment($enforced);
    $pending = $enforced->handle($request);
    $other = $enforced->handle(rebuiltFromChain($payment, $enforced, $withOwnToken));
    $finished = $enforced->handle($request);

    expect($pending->getStatusCode())->toBe(202)
        ->and($other->getStatusCode())->toBe(400)
        ->and((string) $finished->getBody())->toBe('paid content');
})->with(['without a token' => [false], 'with a token of another challenge' => [true]]);

it('keeps the challenge out of shared caches', function (): void {
    $page = new PaidPage([new Response(200, [], 'paid content')]);

    expect(paidPageEnforcer($page)->process(new ServerRequest('GET', '/premium'), $page)->getHeaderLine('Cache-Control'))->toBe('no-store');
});
