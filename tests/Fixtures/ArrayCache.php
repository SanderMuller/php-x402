<?php declare(strict_types=1);

namespace X402\Tests\Fixtures;

use DateInterval;
use Psr\SimpleCache\CacheInterface;
use Throwable;

final class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $store = [];

    public bool $acceptsWrites = true;

    public ?Throwable $writeFailure = null;

    /** @var list<int> */
    public array $ttls = [];

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store[$key] ?? $default;
    }

    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        $this->ttls[] = is_int($ttl) ? $ttl : 0;

        if ($this->writeFailure instanceof Throwable) {
            throw $this->writeFailure;
        }

        if ($this->acceptsWrites) {
            $this->store[$key] = $value;
        }

        return $this->acceptsWrites;
    }

    public function delete(string $key): bool
    {
        if ($this->acceptsWrites) {
            unset($this->store[$key]);
        }

        return $this->acceptsWrites;
    }

    public function clear(): bool
    {
        $this->store = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = $this->get($k, $default);
        }

        return $out;
    }

    /**
     * @param  iterable<mixed, mixed>  $values
     */
    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        foreach ($values as $k => $v) {
            if (! is_string($k)) {
                continue;
            }

            $this->set($k, $v, $ttl);
        }

        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach ($keys as $k) {
            $this->delete($k);
        }

        return true;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->store);
    }
}
