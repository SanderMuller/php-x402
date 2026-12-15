<?php

declare(strict_types=1);

use X402\Replay\Psr16NonceStore;
use X402\Tests\Fixtures\ArrayCache;

it('claims a nonce and rejects duplicates', function (): void {
    $store = new Psr16NonceStore(new ArrayCache());

    expect($store->claim('eip155:8453', '0xabc', '0xdead', 60))->toBeTrue()
        ->and($store->claim('eip155:8453', '0xabc', '0xdead', 60))->toBeFalse();
});

it('uses the configured prefix', function (): void {
    $cache = new ArrayCache();
    $store = new Psr16NonceStore($cache, 'custom_');

    $store->claim('eip155:8453', '0xabc', '0xdead', 60);

    expect(array_key_first($cache->store))->toStartWith('custom_');
});

it('only uses key characters every PSR-16 store accepts, whatever the payer sends', function (): void {
    // PSR-16 reserves {}()/\@: and strict stores (symfony/cache) throw on them.
    $cache = new ArrayCache();
    $store = new Psr16NonceStore($cache);

    $store->claim('eip155:8453', '0xabc', '0xdead', 60);
    $store->claim('eip155:8453', '{}()/\\@:', "\n", 60);

    expect($cache->store)->toHaveCount(2)
        ->and(array_keys($cache->store))->each->toMatch('/^[A-Za-z0-9_.]{1,64}$/D');
});

it('keeps network, payer and nonce apart and ignores address case', function (): void {
    $store = new Psr16NonceStore(new ArrayCache());

    expect($store->claim('eip155:1', '0xabc', '0xdead', 60))->toBeTrue()
        ->and($store->claim('eip155:2', '0xabc', '0xdead', 60))->toBeTrue()
        ->and($store->claim('eip155:1', '0xabd', '0xdead', 60))->toBeTrue()
        ->and($store->claim('eip155:1', '0xabc', '0xdeae', 60))->toBeTrue()
        ->and($store->claim('eip155:1', '0xABC', '0xDEAD', 60))->toBeFalse();
});
