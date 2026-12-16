<?php

declare(strict_types=1);

use X402\Extensions\RetryToken;
use X402\Protocol\PaymentSignature;

/**
 * @param  array<string, mixed>|null  $extensions
 */
function paymentWithExtensions(?array $extensions): PaymentSignature
{
    return new PaymentSignature('exact', 'eip155:8453', ['signature' => '0xsig'], x402Version: 2, extensions: $extensions);
}

it('makes another token for every challenge', function (): void {
    $first = RetryToken::from(paymentWithExtensions(RetryToken::challengeExtension()));
    $second = RetryToken::from(paymentWithExtensions(RetryToken::challengeExtension()));

    expect($first)->toMatch('/^[0-9a-f]{32}$/')
        ->and($second)->not->toBe($first);
});

it('reads no token from extensions that do not hold one', function (mixed $entry): void {
    expect(RetryToken::from(paymentWithExtensions([RetryToken::EXTENSION_KEY => $entry])))->toBeNull();
})->with([
    'a string' => ['text'],
    'no info' => [[]],
    'info is a string' => [['info' => 'text']],
    'an empty token' => [['info' => ['token' => '']]],
    'a short token' => [['info' => ['token' => 'abc']]],
    'a token with a line break' => [['info' => ['token' => str_repeat('a', 32) . "\n"]]],
    'a token that is a number' => [['info' => ['token' => 5]]],
]);

it('strips only the token', function (): void {
    $bazaar = ['bazaar' => ['info' => ['output' => 'json']]];

    expect(RetryToken::strip(paymentWithExtensions([...$bazaar, ...RetryToken::challengeExtension()])))
        ->toEqual(paymentWithExtensions($bazaar))
        ->and(RetryToken::strip(paymentWithExtensions(RetryToken::challengeExtension())))
        ->toEqual(paymentWithExtensions(null));
});
