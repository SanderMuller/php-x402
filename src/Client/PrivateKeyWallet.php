<?php

declare(strict_types=1);

namespace X402\Client;

use Elliptic\EC;
use InvalidArgumentException;
use kornrunner\Keccak;
use X402\Schemes\Evm\SignatureExporter;
use X402\Support\Hex;

/**
 * Reference Wallet implementation that signs in-process with a raw private
 * key. Suitable for tests, CLI tooling, and development. For production,
 * prefer a KMS-backed Wallet implementation.
 */
final readonly class PrivateKeyWallet implements Wallet
{
    private string $address;

    private string $privateKeyHex;

    public function __construct(string $privateKey)
    {
        $this->privateKeyHex = Hex::privateKey($privateKey);
        $this->address = $this->deriveAddress($this->privateKeyHex);
    }

    public function address(): string
    {
        return $this->address;
    }

    public function signDigest(string $digest): string
    {
        $hex = str_starts_with($digest, '0x') ? substr($digest, 2) : $digest;

        $ec = new EC('secp256k1');
        $signingKey = $ec->keyFromPrivate($this->privateKeyHex, 'hex');
        $sig = $signingKey->sign($hex, false, ['canonical' => true]);

        return SignatureExporter::toHex65($sig);
    }

    private function deriveAddress(string $privateKeyHex): string
    {
        $ec = new EC('secp256k1');
        $key = $ec->keyFromPrivate($privateKeyHex, 'hex');

        $pubHex = $key->getPublic(false, 'hex');

        if (! is_string($pubHex)) {
            throw new InvalidArgumentException('KeyPair::getPublic did not return a string.');
        }

        // Drop leading 0x04 marker.
        $stripped = substr($pubHex, 2);
        $hash = Keccak::hash(hex2bin($stripped), 256);

        return '0x' . substr($hash, 24);
    }
}
