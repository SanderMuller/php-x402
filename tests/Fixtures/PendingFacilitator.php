<?php declare(strict_types=1);

namespace X402\Tests\Fixtures;

use X402\Facilitator\DiscoveryPage;
use X402\Facilitator\DiscoveryQuery;
use X402\Facilitator\FacilitatorClient;
use X402\Facilitator\SettleResult;
use X402\Facilitator\SupportedKinds;
use X402\Facilitator\VerifyResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

final readonly class PendingFacilitator implements FacilitatorClient
{
    public function __construct(
        public string $tracker = 'tracker-async-1',
        public string $network = 'eip155:8453',
        public string $payer = '0xpayerFromFac',
        public string $transaction = '',
    ) {}

    public function verify(PaymentSignature $signature, PaymentRequired $challenge): VerifyResult
    {
        return new VerifyResult(isValid: true, payer: $this->payer);
    }

    public function settle(PaymentSignature $signature, PaymentRequired $challenge): SettleResult
    {
        return SettleResult::pending($this->tracker, $this->network, $this->payer, $this->transaction);
    }

    public function supported(): SupportedKinds
    {
        return new SupportedKinds(kinds: []);
    }

    public function discoverResources(DiscoveryQuery $query = new DiscoveryQuery()): DiscoveryPage
    {
        return new DiscoveryPage(items: [], limit: $query->limit, offset: $query->offset, total: 0);
    }
}
