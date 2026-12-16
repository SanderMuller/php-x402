<?php

declare(strict_types=1);

/**
 * The paid server that tests/Conformance/run.sh starts and probes. It keeps
 * its state in files, because the probe kills and restarts it.
 */
require __DIR__ . '/../../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Filesystem\Filesystem;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use X402\Facilitator\CoinbaseFacilitator;
use X402\Protocol\PaymentRequired;
use X402\Replay\CallbackNonceStore;
use X402\Replay\Psr16PendingPaymentStore;
use X402\Schemes\Evm\ExactScheme;
use X402\Server\PaymentEnforcer;
use X402\Server\PaymentResponseCache;
use X402\Server\RegexPriceTable;

$offer = static fn (string $amount): PaymentRequired => new PaymentRequired(
    scheme: ExactScheme::NAME,
    network: 'eip155:84532',
    amount: $amount,
    asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
    payTo: '0x000000000000000000000000000000000000bEEf',
);

$prices = new RegexPriceTable();
$prices->add('#^/(paid|cheap)$#', $offer('10000'));
$prices->add('#^/expensive$#', $offer('50000'));
$prices->add('#^/items/[^/]+/premium$#', $offer('20000'));

$cache = new Repository(new FileStore(new Filesystem(), (string) getenv('X402_STATE_DIR')));
$factory = new HttpFactory();
$schemes = [ExactScheme::NAME => new ExactScheme()];

$enforcer = new PaymentEnforcer(
    priceTable: $prices,
    facilitator: CoinbaseFacilitator::default(
        new Client(['timeout' => 3, 'http_errors' => false]),
        $factory,
        (string) getenv('X402_FACILITATOR_URL'),
    ),
    nonceStore: new CallbackNonceStore(static fn (string $key, int $ttl): bool => $cache->add($key, 1, $ttl)),
    schemes: $schemes,
    responseFactory: $factory,
    streamFactory: $factory,
    pendingPayments: new Psr16PendingPaymentStore($cache),
);

$page = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'paid content');
    }
};

$paidPage = new readonly class ($enforcer, $page) implements RequestHandlerInterface {
    public function __construct(private PaymentEnforcer $enforcer, private RequestHandlerInterface $page) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->enforcer->process($request, $this->page);
    }
};

$request = ServerRequest::fromGlobals();
$response = getenv('X402_RESPONSE_CACHE') === '1'
    ? (new PaymentResponseCache($cache, $factory, $factory, $schemes))->process($request, $paidPage)
    : $paidPage->handle($request);

http_response_code($response->getStatusCode());

foreach ($response->getHeaders() as $name => $values) {
    foreach ($values as $value) {
        header(sprintf('%s: %s', $name, $value), false);
    }
}

echo $response->getBody();
