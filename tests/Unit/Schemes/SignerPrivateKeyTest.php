<?php

declare(strict_types=1);

use X402\Client\PrivateKeyWallet;
use X402\Schemes\Evm\AuthorizationSigner;
use X402\Schemes\Evm\Permit2Authorization;
use X402\Schemes\Evm\Permit2Signer;
use X402\Schemes\Upto\UptoAuthorization;
use X402\Schemes\Upto\UptoSigner;

it('refuses a private key that is not 32 bytes of hex', function (Closure $sign, string $key): void {
    $sign($key);
})->with([
    'PrivateKeyWallet' => [static fn (string $key): PrivateKeyWallet => new PrivateKeyWallet($key)],
    'AuthorizationSigner' => [static fn (string $key): array => (new AuthorizationSigner())->sign(
        ['name' => 'USDC', 'version' => '2', 'chainId' => 84532, 'verifyingContract' => '0x' . str_repeat('a', 40)],
        ['from' => '0x' . str_repeat('1', 40), 'to' => '0x' . str_repeat('2', 40), 'value' => '1', 'validAfter' => 0, 'validBefore' => 1, 'nonce' => '0x' . str_repeat('0', 64)],
        $key,
    )],
    'Permit2Signer' => [static fn (string $key): array => (new Permit2Signer())->sign(
        84532,
        new Permit2Authorization('0x' . str_repeat('a', 40), '1', '0x' . str_repeat('1', 40), '0x' . str_repeat('2', 40), '1', '1', '0x' . str_repeat('3', 40), '0'),
        $key,
    )],
    'UptoSigner' => [static fn (string $key): array => (new UptoSigner())->sign(
        84532,
        new UptoAuthorization('0x' . str_repeat('a', 40), '1', '0x' . str_repeat('1', 40), '0x' . str_repeat('2', 40), '1', '1', '0x' . str_repeat('3', 40), '0', '0x' . str_repeat('4', 40)),
        $key,
    )],
])->with([
    'too short' => '0x1234',
    'not hex' => '0x' . str_repeat('z', 64),
])->throws(InvalidArgumentException::class, 'Private key must be 32 bytes hex.');
