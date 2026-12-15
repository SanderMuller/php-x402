<?php

declare(strict_types=1);

namespace X402\Support;

use InvalidArgumentException;

/**
 * Hex-string helpers shared across the EVM/Upto schemes and the HD wallet.
 *
 * `hex2bin` returns `false` on odd-length or non-hex input AND raises an
 * E_WARNING — surfacing those as a typed exception keeps callers from having
 * to guard the boolean themselves.
 */
final class Hex
{
    public static function toBinary(string $hex): string
    {
        $bin = hex2bin($hex);

        if ($bin === false) {
            throw new InvalidArgumentException(sprintf('Invalid hex input: "%s".', $hex));
        }

        return $bin;
    }

    /**
     * Strip the optional `0x` prefix from a private key, and refuse anything
     * that is not 32 bytes. elliptic-php signs with whatever hex it is given,
     * so a truncated key yields a valid signature from the wrong address.
     */
    public static function privateKey(string $privateKey): string
    {
        $hex = str_starts_with($privateKey, '0x') ? substr($privateKey, 2) : $privateKey;

        if (\strlen($hex) !== 64 || ! ctype_xdigit($hex)) {
            throw new InvalidArgumentException('Private key must be 32 bytes hex.');
        }

        return $hex;
    }
}
