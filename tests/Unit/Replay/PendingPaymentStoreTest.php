<?php

declare(strict_types=1);

use X402\Replay\InMemoryPendingPaymentStore;
use X402\Replay\PendingPaymentStoreContract;
use X402\Replay\Psr16PendingPaymentStore;
use X402\Tests\Fixtures\ArrayCache;

it('gives an entry to the first taker only', function (Closure $make): void {
    /** @var PendingPaymentStoreContract $store */
    $store = $make();

    expect($store->take('key'))->toBeNull();

    $store->remember('key', 'old', 60);
    $store->remember('key', 'state', 60);
    $store->remember('other', 'state 2', 60);

    expect($store->take('key'))->toBe('state')
        ->and($store->take('key'))->toBeNull()
        ->and($store->take('other'))->toBe('state 2');
})->with([
    'in memory' => [static fn (): PendingPaymentStoreContract => new InMemoryPendingPaymentStore()],
    'PSR-16' => [static fn (): PendingPaymentStoreContract => new Psr16PendingPaymentStore(new ArrayCache())],
]);

it('forgets an in-memory entry after its TTL', function (): void {
    $store = new InMemoryPendingPaymentStore();
    $store->remember('key', 'state', 0);

    expect($store->take('key'))->toBeNull();
});

it('only uses key characters every PSR-16 store accepts', function (): void {
    $cache = new ArrayCache();
    (new Psr16PendingPaymentStore($cache))->remember(hash('sha256', 'x'), 'state', 60);

    expect(array_key_first($cache->store))->toMatch('/^x402_pending_[A-Za-z0-9_.]+$/');
});

it('reports a cache that does not store the entry', function (): void {
    $cache = new ArrayCache();
    $cache->acceptsWrites = false;

    (new Psr16PendingPaymentStore($cache))->remember('key', 'state', 60);
})->throws(RuntimeException::class, 'did not store');

it('does not give an entry that the cache could not delete', function (): void {
    $cache = new ArrayCache();
    $store = new Psr16PendingPaymentStore($cache);
    $store->remember('key', 'state', 60);
    $cache->acceptsWrites = false;

    expect($store->take('key'))->toBeNull();
});
