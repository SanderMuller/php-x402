<?php

declare(strict_types=1);

namespace X402\Extensions;

use X402\Protocol\PaymentSignature;

/**
 * A secret that the server puts in every v2 challenge, and that the client
 * sends back in its payment. Spec v2 §5.1.2 makes clients echo extensions, and
 * the TypeScript, Python and Go clients do.
 *
 * It tells the buyer from somebody who read the payment on chain. The signed
 * authorization and its signature are public there once the payment settles, so
 * they do not prove that a request comes from the buyer. Only answer a payment
 * a second time when it has this token, and bind the answer to it.
 */
final class RetryToken
{
    public const string EXTENSION_KEY = 'php-x402-retry-token';

    /**
     * The extensions block for one challenge. Make a new one for every
     * challenge, and keep the challenge out of shared caches.
     *
     * @return array<string, array{info: array{token: string}, schema: array<string, mixed>}>
     */
    public static function challengeExtension(): array
    {
        return [
            self::EXTENSION_KEY => [
                'info' => ['token' => bin2hex(random_bytes(16))],
                'schema' => [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'object',
                    'properties' => ['token' => ['type' => 'string']],
                    'required' => ['token'],
                ],
            ],
        ];
    }

    /**
     * The token that the client sent back, or null when there is none.
     */
    public static function from(PaymentSignature $signature): ?string
    {
        $entry = $signature->extensions[self::EXTENSION_KEY] ?? null;
        $info = is_array($entry) ? ($entry['info'] ?? null) : null;
        $token = is_array($info) ? ($info['token'] ?? null) : null;

        return is_string($token) && preg_match('/^[0-9a-f]{32}$/D', $token) === 1 ? $token : null;
    }

    /**
     * The payment without the token, for the facilitator and for events. The
     * token is only for the server that made it.
     */
    public static function strip(PaymentSignature $signature): PaymentSignature
    {
        $extensions = $signature->extensions ?? [];

        if (! array_key_exists(self::EXTENSION_KEY, $extensions)) {
            return $signature;
        }

        unset($extensions[self::EXTENSION_KEY]);

        return new PaymentSignature(
            scheme: $signature->scheme,
            network: $signature->network,
            payload: $signature->payload,
            x402Version: $signature->x402Version,
            accepted: $signature->accepted,
            extensions: $extensions === [] ? null : $extensions,
            acceptedAsSent: $signature->acceptedAsSent,
        );
    }
}
