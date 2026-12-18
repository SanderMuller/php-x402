<?php

declare(strict_types=1);

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\Uri;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use X402\Exceptions\FacilitatorException;
use X402\Facilitator\CoinbaseFacilitator;
use X402\Facilitator\DispatchingFacilitator;
use X402\Facilitator\FacilitatorClient;
use X402\Facilitator\PaymentOutcome;
use X402\Facilitator\PaymentOutcomeKind;
use X402\Facilitator\VerifyResult;
use X402\Protocol\PaymentRequired;
use X402\Replay\InMemoryNonceStore;
use X402\Replay\InMemoryPendingPaymentStore;
use X402\Replay\PendingPaymentStoreContract;
use X402\Replay\Psr16PendingPaymentStore;
use X402\Schemes\Evm\ExactScheme;
use X402\Server\PaymentEnforcer;
use X402\Server\PaymentResponseCache;
use X402\Server\StaticPriceTable;
use X402\Tests\Fixtures\ArrayCache;
use X402\Tests\Fixtures\FacilitatorAnswer;
use X402\Tests\Fixtures\PendingFacilitator;
use X402\Tests\Fixtures\SignedRequest;

/**
 * Answers each endpoint from its own list and counts the calls.
 */
final class EndpointScript implements ClientInterface
{
    /** @var array<string, int> */
    public array $calls = ['verify' => 0, 'settle' => 0];

    /**
     * @param  array<string, list<Response>>  $answers
     */
    public function __construct(private array $answers) {}

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $endpoint = basename($request->getUri()->getPath());
        $this->calls[$endpoint]++;

        return array_shift($this->answers[$endpoint]) ?? throw new RuntimeException('Unexpected call to ' . $endpoint);
    }
}

final class CountedContent implements RequestHandlerInterface
{
    public int $runs = 0;

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->runs++;

        return new Response(200, [], 'paid content');
    }
}

/**
 * @param  list<string|Response>  $settle
 * @param  list<string|Response>  $verify
 */
function endpointScript(array $settle, array $verify = [FacilitatorAnswer::VERIFIED]): EndpointScript
{
    $toResponses = static fn (array $answers): array => array_map(
        static fn (string|Response $answer): Response => is_string($answer) ? new Response(200, [], $answer) : $answer,
        $answers,
    );

    return new EndpointScript(['verify' => $toResponses($verify), 'settle' => $toResponses($settle)]);
}

function resendEnforcer(ClientInterface|FacilitatorClient $facilitator, ?PendingPaymentStoreContract $store, ?Closure $onOutcome = null, ?StaticPriceTable $prices = null): PaymentEnforcer
{
    $factory = new Psr17Factory();
    $offer = new PaymentRequired('exact', 'eip155:84532', '10000', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', '0x000000000000000000000000000000000000beef');

    return new PaymentEnforcer(
        priceTable: $prices ?? new StaticPriceTable(['/premium' => [$offer], '/other' => [$offer]]),
        facilitator: new DispatchingFacilitator(
            $facilitator instanceof ClientInterface ? CoinbaseFacilitator::default($facilitator, $factory) : $facilitator,
            $onOutcome,
        ),
        nonceStore: new InMemoryNonceStore(),
        schemes: ['exact' => new ExactScheme()],
        responseFactory: $factory,
        streamFactory: $factory,
        pendingPayments: $store,
    );
}

it('answers 202 with the transaction while the settlement is pending, without asking for a new payment', function (): void {
    $response = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX]), new InMemoryPendingPaymentStore())->process(SignedRequest::get(), new CountedContent());

    expect($response->getStatusCode())->toBe(202)
        ->and(json_decode((string) $response->getBody(), true))->toBe(['status' => 'pending', 'transaction' => '0xabc'])
        ->and(json_decode((string) base64_decode($response->getHeaderLine('PAYMENT-RESPONSE'), true), true))->toBe([
            'success' => false,
            'transaction' => '0xabc',
            'network' => 'eip155:84532',
            'payer' => '0xf',
            'tracker' => '0xabc',
            'errorReason' => 'settlement_pending',
        ])
        ->and($response->hasHeader('PAYMENT-REQUIRED'))->toBeFalse();
});

it('delivers once when the same payment is sent again after the transaction confirmed', function (): void {
    $http = endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]);
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $request = SignedRequest::get();

    $statuses = array_map(fn (): int => $enforcer->process($request, $content)->getStatusCode(), range(1, 4));

    expect($statuses)->toBe([202, 202, 200, 400])
        // For the first attempt and for the delivery, not for the one in between.
        ->and($content->runs)->toBe(2)
        // A second verify would refuse the payment: its nonce is used by then.
        ->and($http->calls)->toBe(['verify' => 1, 'settle' => 5]);
});

it('finishes a pending payment after its authorization expired', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get(validBefore: time() + 2);

    expect($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(202);

    sleep(3);

    expect($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(200);
});

it('keeps answering 202 when a later failure is not about the same transaction', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::NONCE_USED, FacilitatorAnswer::SETTLED_TX]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());
    $second = $enforcer->process($request, new CountedContent());

    expect($second->getStatusCode())->toBe(202)
        ->and((string) $second->getBody())->toContain('0xabc')
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(200);
});

it('does not ask for a new payment when the transaction itself failed', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::REVERTED_TX]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());
    $second = $enforcer->process($request, new CountedContent());

    expect($second->getStatusCode())->toBe(400)
        ->and((string) base64_decode($second->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('transaction_failed: payer 0xf may have been charged.')
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(400);
});

it('asks for a new payment only when the buyer was not charged', function (string $answer, int $status): void {
    // Somebody can copy the payment from the transaction and submit it first.
    // The buyer is then charged, and the facilitator reports a failure.
    $content = new CountedContent();
    $response = resendEnforcer(endpointScript([$answer]), new InMemoryPendingPaymentStore())->process(SignedRequest::get(), $content);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getBody())->not->toContain('paid content');
})->with([
    'transaction failed' => [FacilitatorAnswer::REVERTED_TX, 400],
    'nonce used' => [FacilitatorAnswer::NONCE_USED, 400],
    'refused before it was sent' => [FacilitatorAnswer::REFUSED, 402],
]);

it('does not let a pending payment buy another resource', function (): void {
    $http = endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]);
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $request = SignedRequest::get();

    $enforcer->process($request, $content);

    expect($enforcer->process($request->withUri(new Uri('/other')), $content)->getStatusCode())->toBe(400)
        ->and($content->runs)->toBe(1)
        ->and($http->calls['settle'])->toBe(2)
        // The refused attempt did not use up the pending payment.
        ->and($enforcer->process($request, $content)->getStatusCode())->toBe(200);
});

it('lets the buyer send the same payment again after the facilitator failed', function (EndpointScript $http, int $verifyCalls, int $settleCalls, int $runs): void {
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $request = SignedRequest::get();

    // The host still sees the exception.
    expect(fn (): ResponseInterface => $enforcer->process($request, $content))->toThrow(FacilitatorException::class)
        ->and($enforcer->process($request, $content)->getStatusCode())->toBe(200)
        ->and($enforcer->process($request, $content)->getStatusCode())->toBe(400)
        ->and($content->runs)->toBe($runs)
        ->and($http->calls)->toBe(['verify' => $verifyCalls, 'settle' => $settleCalls]);
})->with([
    'on verify' => [endpointScript([FacilitatorAnswer::SETTLED_TX], [new Response(503, [], 'busy'), FacilitatorAnswer::VERIFIED]), 2, 1, 1],
    'on settle' => [endpointScript([new Response(503, [], 'busy'), FacilitatorAnswer::SETTLED_TX]), 1, 2, 2],
]);

it('remembers the transaction when the facilitator fails on a later attempt', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, new Response(503), FacilitatorAnswer::NONCE_USED]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());

    expect(fn (): ResponseInterface => $enforcer->process($request, new CountedContent()))->toThrow(FacilitatorException::class)
        ->and((string) $enforcer->process($request, new CountedContent())->getBody())->toContain('0xabc');
});

it('refuses the second attempt as a replay without a store', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX]), null);
    $request = SignedRequest::get();

    expect($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(202)
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(400);
});

it('still reports the pending settlement when the store fails', function (): void {
    $broken = new class implements PendingPaymentStoreContract {
        public function remember(string $key, string $state, int $ttlSeconds): void
        {
            throw new RuntimeException('store is down');
        }

        public function take(string $key): ?string
        {
            return null;
        }
    };

    expect(resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX]), $broken)->process(SignedRequest::get(), new CountedContent())->getStatusCode())->toBe(202)
        ->and(fn (): ResponseInterface => resendEnforcer(endpointScript([new Response(503)]), $broken)->process(SignedRequest::get(), new CountedContent()))
        ->toThrow(FacilitatorException::class);
});

it('works behind PaymentResponseCache, which then replays the delivered content', function (): void {
    $factory = new Psr17Factory();
    $cache = new PaymentResponseCache(new ArrayCache(), $factory, $factory, ['exact' => new ExactScheme()]);
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]), new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $inner = new readonly class ($enforcer, $content) implements RequestHandlerInterface {
        public function __construct(private PaymentEnforcer $enforcer, private CountedContent $content) {}

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            return $this->enforcer->process($request, $this->content);
        }
    };
    $request = SignedRequest::get();

    $statuses = array_map(fn (): int => $cache->process($request, $inner)->getStatusCode(), range(1, 3));

    expect($statuses)->toBe([202, 200, 200])
        ->and($content->runs)->toBe(2);
});

it('emits one pending outcome and then one settled outcome', function (): void {
    $kinds = [];
    $enforcer = resendEnforcer(
        endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]),
        new InMemoryPendingPaymentStore(),
        function (PaymentOutcome $outcome) use (&$kinds): void {
            $kinds[] = $outcome->kind;
        },
    );
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());
    $enforcer->process($request, new CountedContent());

    expect($kinds)->toBe([PaymentOutcomeKind::SettlePending, PaymentOutcomeKind::SettleSucceeded]);
});

it('does not ask for a new payment when the first settlement may have succeeded', function (): void {
    // The first answer was lost. A 402 here makes clients pay a second time by themselves.
    $enforcer = resendEnforcer(endpointScript([new Response(504), FacilitatorAnswer::NONCE_USED]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    expect(fn (): ResponseInterface => $enforcer->process($request, new CountedContent()))->toThrow(FacilitatorException::class);

    $second = $enforcer->process($request, new CountedContent());

    expect($second->getStatusCode())->toBe(400)
        ->and((string) base64_decode($second->getHeaderLine('PAYMENT-REQUIRED'), true))->toContain('invalid_exact_evm_nonce_already_used');
});

it('never asks for a new payment after a lost answer, whatever transaction fails later', function (EndpointScript $http, array $statuses): void {
    // The facilitator can send a second transaction for the same payment. The
    // first one charges the buyer, so the second one fails.
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    expect(fn (): ResponseInterface => $enforcer->process($request, new CountedContent()))->toThrow(FacilitatorException::class)
        ->and(array_map(fn (): int => $enforcer->process($request, new CountedContent())->getStatusCode(), $statuses))->toBe($statuses);
})->with([
    'second transaction failed' => [endpointScript([new Response(504), FacilitatorAnswer::REVERTED_SECOND_TX]), [400]],
    'second transaction pending, then failed' => [endpointScript([new Response(504), FacilitatorAnswer::SENT_SECOND_TX, FacilitatorAnswer::SENT_SECOND_TX, FacilitatorAnswer::REVERTED_SECOND_TX]), [202, 400]],
]);

it('asks for a new payment when only the verify answer was lost', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::REFUSED], [new Response(504), FacilitatorAnswer::VERIFIED]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    expect(fn (): ResponseInterface => $enforcer->process($request, new CountedContent()))->toThrow(FacilitatorException::class)
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(402);
});

it('does not let a pending payment buy the same path with another query or host', function (string $other): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]), new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $first = SignedRequest::get('https://a.test/premium?size=small');

    expect($enforcer->process($first, $content)->getStatusCode())->toBe(202)
        ->and($enforcer->process($first->withUri(new Uri($other)), $content)->getStatusCode())->toBe(400)
        ->and($content->runs)->toBe(1)
        ->and($enforcer->process($first, $content)->getStatusCode())->toBe(200);
})->with([['https://a.test/premium?size=large'], ['https://b.test/premium?size=small']]);

it('keeps the tracker of the facilitator when the same payment is sent again', function (): void {
    $facilitator = new PendingFacilitator(tracker: 'job-1', network: 'eip155:84532', transaction: '0xabc');
    $enforcer = resendEnforcer($facilitator, new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());

    $response = $enforcer->process($request, new CountedContent());

    expect(json_decode((string) $response->getBody(), true))->toBe(['status' => 'pending', 'transaction' => '0xabc'])
        ->and(json_decode((string) base64_decode($response->getHeaderLine('PAYMENT-RESPONSE'), true), true))->toMatchArray(['tracker' => 'job-1', 'transaction' => '0xabc']);
});

it('does not let another payment or method take over an unfinished payment', function (): void {
    $enforcer = resendEnforcer(endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]), new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $request = SignedRequest::get(nonce: '0x1');
    // Its nonce is used, so only the unfinished payment could let it in.
    $sameNonce = SignedRequest::get(validBefore: time() + 30, nonce: '0x1');

    expect($enforcer->process($request, $content)->getStatusCode())->toBe(202)
        ->and($enforcer->process($sameNonce, $content)->getStatusCode())->toBe(400)
        ->and($enforcer->process($request->withMethod('POST'), $content)->getStatusCode())->toBe(400)
        ->and($content->runs)->toBe(1)
        ->and($enforcer->process($request, $content)->getStatusCode())->toBe(200);
});

it('keeps waiting for the first transaction when a second one fails', function (): void {
    $enforcer = resendEnforcer(endpointScript([
        FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX,
        FacilitatorAnswer::REVERTED_SECOND_TX,
        FacilitatorAnswer::SENT_SECOND_TX, FacilitatorAnswer::SENT_SECOND_TX,
        FacilitatorAnswer::REVERTED_SECOND_TX,
    ]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();

    foreach (range(1, 4) as $attempt) {
        $response = $enforcer->process($request, new CountedContent());

        expect($response->getStatusCode())->toBe(202, 'attempt ' . $attempt)
            ->and((string) $response->getBody())->toContain('0xabc');
    }
});

it('lets the buyer send the payment again when a settlement listener throws', function (): void {
    $isFirst = true;
    $enforcer = resendEnforcer(
        endpointScript([FacilitatorAnswer::SETTLED_TX, FacilitatorAnswer::SETTLED_TX]),
        new InMemoryPendingPaymentStore(),
        function () use (&$isFirst): void {
            if ($isFirst) {
                $isFirst = false;

                throw new LogicException('listener is broken');
            }
        },
    );
    $request = SignedRequest::get();

    expect(fn (): ResponseInterface => $enforcer->process($request, new CountedContent()))->toThrow(LogicException::class)
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(200);
});

it('does not run the page for a payment the facilitator rejects, and does not keep it', function (): void {
    $http = endpointScript([], ['{"isValid":false,"invalidReason":"insufficient_funds"}']);
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore());
    $content = new CountedContent();
    $request = SignedRequest::get();

    expect($enforcer->process($request, $content)->getStatusCode())->toBe(402)
        ->and($enforcer->process($request, $content)->getStatusCode())->toBe(400)
        ->and($content->runs)->toBe(0)
        ->and($http->calls)->toBe(['verify' => 1, 'settle' => 0]);
});

it('keeps an unfinished payment for one hour from the first attempt', function (): void {
    $cache = new ArrayCache();
    $enforcer = resendEnforcer(
        endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]),
        new Psr16PendingPaymentStore($cache),
    );
    $request = SignedRequest::get();

    $enforcer->process($request, new CountedContent());
    sleep(1);
    $enforcer->process($request, new CountedContent());

    expect($cache->ttls)->toHaveCount(2)
        ->and($cache->ttls[0])->toBeGreaterThan(3590)->toBeLessThanOrEqual(3600)
        ->and($cache->ttls[0])->toBeGreaterThan($cache->ttls[1])
        ->and($enforcer->process($request, new CountedContent())->getStatusCode())->toBe(200);
});

it('tells the page who pays when only the verification named the payer', function (): void {
    $settled = '{"success":true,"transaction":"0xabc","network":"eip155:84532"}';
    $enforcer = resendEnforcer(endpointScript([new Response(504), $settled]), new InMemoryPendingPaymentStore());
    $request = SignedRequest::get();
    $page = new class implements RequestHandlerInterface {
        /** @var list<string|null> */
        public array $payers = [];

        public function handle(ServerRequestInterface $request): ResponseInterface
        {
            $verify = $request->getAttribute('x402.verify');
            $this->payers[] = $verify instanceof VerifyResult ? $verify->payer : null;

            return new Response(200);
        }
    };

    expect(fn (): ResponseInterface => $enforcer->process($request, $page))->toThrow(FacilitatorException::class)
        ->and($enforcer->process($request, $page)->getStatusCode())->toBe(200)
        ->and($page->payers)->toBe(['0xf', '0xf']);
});

it('delivers a payment that was sent to settle before the price changed', function (): void {
    $offer = static fn (string $amount): PaymentRequired => new PaymentRequired('exact', 'eip155:84532', $amount, '0x036CbD53842c5426634e7929541eC2318f3dCF7e', '0x000000000000000000000000000000000000beef');
    $prices = new StaticPriceTable(['/premium' => [$offer('10000')]]);
    $http = endpointScript([FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SENT_TX, FacilitatorAnswer::SETTLED_TX]);
    $enforcer = resendEnforcer($http, new InMemoryPendingPaymentStore(), prices: $prices);
    $enforcer->process(SignedRequest::get(), new CountedContent());

    $prices->set('/premium', $offer('20000'));

    expect($enforcer->process(SignedRequest::get(), new CountedContent())->getStatusCode())->toBe(200)
        ->and($enforcer->process(SignedRequest::get(nonce: '0x2'), new CountedContent())->getStatusCode())->toBe(400);
});
