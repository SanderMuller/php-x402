<?php

declare(strict_types=1);

namespace X402\Replay;

/**
 * In-process store for tests and single-worker setups. Other workers do not
 * see its entries.
 */
final class InMemoryPendingPaymentStore implements PendingPaymentStoreContract
{
    /** @var array<string, array{state: string, expiresAt: int}> */
    private array $store = [];

    public function remember(string $key, string $state, int $ttlSeconds): void
    {
        $now = time();
        $this->store = array_filter($this->store, static fn (array $entry): bool => $entry['expiresAt'] > $now);
        $this->store[$key] = ['state' => $state, 'expiresAt' => $now + $ttlSeconds];
    }

    public function take(string $key): ?string
    {
        $entry = $this->store[$key] ?? null;
        unset($this->store[$key]);

        return $entry !== null && $entry['expiresAt'] > time() ? $entry['state'] : null;
    }
}
