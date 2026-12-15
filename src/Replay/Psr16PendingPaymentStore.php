<?php

declare(strict_types=1);

namespace X402\Replay;

use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/**
 * PSR-16 (simple-cache) backed store.
 *
 * PSR-16 cannot read and delete in one step, so two requests that arrive at
 * the same moment can both take an entry. See
 * `PendingPaymentStoreContract::take()` for what that allows. Implement the
 * contract with Redis `GETDEL` if that matters for your content.
 */
final readonly class Psr16PendingPaymentStore implements PendingPaymentStoreContract
{
    public function __construct(
        private CacheInterface $cache,
        private string $prefix = 'x402_pending_',
    ) {}

    public function remember(string $key, string $state, int $ttlSeconds): void
    {
        if (! $this->cache->set($this->prefix . $key, $state, $ttlSeconds)) {
            throw new RuntimeException('The cache did not store the unfinished payment.');
        }
    }

    public function take(string $key): ?string
    {
        $state = $this->cache->get($this->prefix . $key);

        if (! is_string($state)) {
            return null;
        }

        // An entry that stays in the cache could be taken again.
        return $this->cache->delete($this->prefix . $key) ? $state : null;
    }
}
