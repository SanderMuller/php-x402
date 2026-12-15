<?php

declare(strict_types=1);

use X402\Client\SpendingLimits;
use X402\Protocol\PaymentRequired;
use X402\Testing\PaymentRequiredBuilder;
use X402\Tests\Fixtures\FakeToken;

function limitedOffer(string $amount = '10000', string $network = 'eip155:8453', string $asset = PaymentRequiredBuilder::USDC_BASE_MAINNET): PaymentRequired
{
    return new PaymentRequired('exact', $network, $amount, $asset, '0x00000000000000000000000000000000000000ff');
}

it('allows up to $1 of known USDC by default', function (): void {
    $limits = new SpendingLimits();

    expect($limits->refusal(limitedOffer('1000000')))->toBeNull()
        ->and($limits->refusal(limitedOffer('1000001')))->toContain('above the maximum of 1000000')
        // Longer than PHP_INT_MAX.
        ->and($limits->refusal(limitedOffer(str_repeat('9', 40))))->toContain('above the maximum')
        ->and($limits->refusal(limitedOffer(asset: strtolower(PaymentRequiredBuilder::USDC_BASE_MAINNET))))->toBeNull()
        // v1 servers name the network by slug.
        ->and($limits->refusal(limitedOffer('1000001', 'base')))->toContain('above the maximum');
});

it('refuses a token it does not know, also when it is USDC on another network', function (): void {
    $limits = new SpendingLimits();

    expect($limits->refusal(limitedOffer(asset: FakeToken::ADDRESS)))->toContain('is not in the spending limits')
        ->and($limits->refusal(limitedOffer(network: 'eip155:137')))->toContain('is not in the spending limits');
});

it('refuses an amount that is not a whole number', function (string $amount): void {
    expect((new SpendingLimits())->refusal(limitedOffer($amount)))->toContain('is not a whole number')
        ->and(SpendingLimits::none()->refusal(limitedOffer($amount)))->toContain('is not a whole number');
})->with([[''], ['-1'], ['0.5'], ['1e3'], [' 1']]);

it('limits the networks, by slug or CAIP-2 name', function (): void {
    foreach (['base', 'eip155:8453'] as $allowed) {
        $limits = new SpendingLimits(networks: [$allowed]);

        expect($limits->refusal(limitedOffer()))->toBeNull()
            ->and($limits->refusal(limitedOffer(network: 'base')))->toBeNull()
            ->and($limits->refusal(limitedOffer(network: 'eip155:84532', asset: '0x036CbD53842c5426634e7929541eC2318f3dCF7e')))
            ->toContain('network is not in the spending limits');
    }

    expect((new SpendingLimits(networks: []))->refusal(limitedOffer()))->toContain('network is not');
});

it('allows a listed token up to its own maximum, on its own network', function (): void {
    $limits = new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => '500']]);

    expect($limits->refusal(limitedOffer('500', asset: strtolower(FakeToken::ADDRESS))))->toBeNull()
        ->and($limits->refusal(limitedOffer('501', asset: FakeToken::ADDRESS)))->toContain('above the maximum of 500')
        ->and($limits->refusal(limitedOffer('1', 'eip155:137', FakeToken::ADDRESS)))->toContain('is not in the spending limits')
        // USDC keeps its own limit.
        ->and($limits->refusal(limitedOffer('1000000')))->toBeNull();
});

it('lets a listed maximum for USDC replace the dollar maximum', function (): void {
    $limits = new SpendingLimits(tokens: ['eip155:8453' => [PaymentRequiredBuilder::USDC_BASE_MAINNET => '2000000']]);

    expect($limits->refusal(limitedOffer('2000000')))->toBeNull()
        ->and($limits->refusal(limitedOffer('2000001')))->toContain('above the maximum of 2000000');
});

it('drops only the dollar maximum with maxUsd null, and every limit with none()', function (): void {
    $noMaximum = new SpendingLimits(maxUsd: null);

    expect($noMaximum->refusal(limitedOffer('999000000')))->toBeNull()
        ->and($noMaximum->refusal(limitedOffer(asset: FakeToken::ADDRESS)))->toContain('is not in the spending limits')
        ->and(SpendingLimits::none()->refusal(limitedOffer('999000000', asset: FakeToken::ADDRESS)))->toBeNull();
});

it('keeps the other maximums with anyToken', function (): void {
    $limits = new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => '500']], anyToken: true);

    expect($limits->refusal(limitedOffer('1000001')))->toContain('above the maximum of 1000000')
        ->and($limits->refusal(limitedOffer('501', asset: FakeToken::ADDRESS)))->toContain('above the maximum of 500')
        ->and($limits->refusal(limitedOffer('999000000', asset: '0x' . str_repeat('b', 40))))->toBeNull();
});

it('rejects a limit that is not a number when it is configured', function (Closure $make): void {
    $make();
})->with([
    'dollar sign' => [static fn (): SpendingLimits => new SpendingLimits(maxUsd: '$1')],
    'negative' => [static fn (): SpendingLimits => new SpendingLimits(maxUsd: '-1')],
    'trailing newline' => [static fn (): SpendingLimits => new SpendingLimits(maxUsd: "1\n")],
    'negative token maximum' => [static fn (): SpendingLimits => new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => -5]])],
    'token in decimals' => [static fn (): SpendingLimits => new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => '5.00']])],
])->throws(InvalidArgumentException::class);

it('takes a token maximum as an integer', function (): void {
    $limits = new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => 500]]);

    expect($limits->refusal(limitedOffer('500', asset: FakeToken::ADDRESS)))->toBeNull()
        ->and($limits->refusal(limitedOffer('501', asset: FakeToken::ADDRESS)))->toContain('above the maximum of 500');
});

it('refuses a second spelling of a network, which would avoid its limits', function (string $network): void {
    $limits = new SpendingLimits(tokens: ['base' => [FakeToken::ADDRESS => '500']], anyToken: true);

    expect($limits->refusal(limitedOffer('999000000', $network)))->toContain('not a valid CAIP-2 name')
        ->and($limits->refusal(limitedOffer('501', $network, FakeToken::ADDRESS)))->toContain('not a valid CAIP-2 name');
})->with([['eip155:08453'], ['EIP155:8453'], ["eip155:8453\n"], ['eip155:']]);
