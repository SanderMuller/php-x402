<?php declare(strict_types=1);

namespace X402\Tests\Fixtures;

use Nyholm\Psr7\ServerRequest;

/**
 * A request that pays 0.01 USDC on Base Sepolia.
 */
final class SignedRequest
{
    /**
     * What a client sends back from the challenge.
     */
    public const array RETRY_TOKEN = ['php-x402-retry-token' => ['info' => ['token' => '000102030405060708090a0b0c0d0e0f']]];

    public static function get(string $path = '/premium', ?int $validBefore = null, string $nonce = '0x1'): ServerRequest
    {
        return new ServerRequest('GET', $path, ['PAYMENT-SIGNATURE' => base64_encode(json_encode([
            'x402Version' => 2,
            'accepted' => ['scheme' => 'exact', 'network' => 'eip155:84532', 'amount' => '10000', 'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e', 'payTo' => '0x000000000000000000000000000000000000beef'],
            'payload' => ['signature' => '0xdead', 'authorization' => [
                'from' => '0xf',
                'to' => '0x000000000000000000000000000000000000beef',
                'value' => '10000',
                'validAfter' => '0',
                'validBefore' => (string) ($validBefore ?? time() + 60),
                'nonce' => $nonce,
            ]],
            'extensions' => self::RETRY_TOKEN,
        ], JSON_THROW_ON_ERROR))]);
    }
}
