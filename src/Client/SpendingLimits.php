<?php

declare(strict_types=1);

namespace X402\Client;

use InvalidArgumentException;
use X402\Protocol\PaymentRequired;
use X402\Schemes\Evm\NetworkRegistry;
use X402\Support\DecimalCompare;
use X402\Support\PriceParser;

/**
 * What a client may pay without asking.
 *
 * The server decides the amount, token and network it asks for, so a client
 * that signs every offer lets any server take any amount. The defaults allow
 * $1 per payment, in the USDC contracts of `NetworkRegistry` only.
 */
final readonly class SpendingLimits
{
    public const string DEFAULT_MAX_USD = '1';

    private const int USDC_DECIMALS = 6;

    /** @var list<string>|null */
    private ?array $networks;

    /** @var array<string, string> Keyed by `tokenKey()`. */
    private array $tokenMaximums;

    /**
     * @param  string|null  $maxUsd  Most to pay per payment in USDC, in dollars: `'0.25'`. `null` = no maximum.
     * @param  list<string>|null  $networks  Networks to pay on: `['eip155:8453']` or `['base']`. `null` = every EVM network.
     * @param  array<string, array<string, int|string>>  $tokens  Other tokens to pay with, and the most to pay per payment in the token's smallest unit: `['eip155:8453' => ['0xToken' => '5000000']]`. For a USDC contract, this replaces `$maxUsd`.
     * @param  bool  $anyToken  Also pay with tokens that are not listed. They have no maximum, because their value is unknown.
     */
    public function __construct(
        private ?string $maxUsd = self::DEFAULT_MAX_USD,
        ?array $networks = null,
        array $tokens = [],
        private bool $anyToken = false,
    ) {
        if ($maxUsd !== null) {
            // Fail on a typo here, not at the first payment.
            PriceParser::toAtomic($maxUsd, self::USDC_DECIMALS);
        }

        $this->networks = $networks === null ? null : array_map(NetworkRegistry::toCaip2(...), $networks);

        $maximums = [];

        foreach ($tokens as $network => $assets) {
            foreach ($assets as $asset => $maximum) {
                $maximum = (string) $maximum;

                if (! ctype_digit($maximum)) {
                    throw new InvalidArgumentException(sprintf(
                        'The maximum for token %s must be a whole number of its smallest unit, got "%s".',
                        $asset,
                        $maximum,
                    ));
                }

                $maximums[self::tokenKey($network, $asset)] = $maximum;
            }
        }

        $this->tokenMaximums = $maximums;
    }

    /**
     * Pay whatever the server asks. Only for servers you trust.
     */
    public static function none(): self
    {
        return new self(maxUsd: null, anyToken: true);
    }

    /**
     * Why this offer may not be paid, or `null` when it may.
     */
    public function refusal(PaymentRequired $offer): ?string
    {
        $network = NetworkRegistry::toCaip2($offer->network);

        if ($this->networks !== null && ! in_array($network, $this->networks, true)) {
            return 'The network is not in the spending limits.';
        }

        // `eip155:08453` is Base too, but no limit below would recognise it.
        if (stripos($network, 'eip155:') === 0 && preg_match('/^eip155:[1-9]\d*$/D', $network) !== 1) {
            return 'The network is not a valid CAIP-2 name.';
        }

        if (! ctype_digit($offer->amount)) {
            return sprintf('The amount "%s" is not a whole number.', $offer->amount);
        }

        $known = NetworkRegistry::get($network);
        $isUsdc = $known !== null && strcasecmp($known['asset'], $offer->asset) === 0;
        $maximum = $this->tokenMaximums[self::tokenKey($network, $offer->asset)] ?? null;

        if ($maximum === null && ! $isUsdc && ! $this->anyToken) {
            return sprintf('The token %s is not in the spending limits.', $offer->asset);
        }

        if ($maximum === null && $isUsdc && $this->maxUsd !== null) {
            $maximum = PriceParser::toAtomic($this->maxUsd, $known['decimals']);
        }

        if ($maximum !== null && DecimalCompare::compare($offer->amount, $maximum) > 0) {
            return sprintf('The amount %s is above the maximum of %s.', $offer->amount, $maximum);
        }

        return null;
    }

    private static function tokenKey(string $network, string $asset): string
    {
        return NetworkRegistry::toCaip2($network) . '/' . strtolower($asset);
    }
}
