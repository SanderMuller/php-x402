<?php

declare(strict_types=1);

use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use X402\Client\ChallengeSigner;
use X402\Client\PrivateKeyWallet;
use X402\Client\SignedRetry;
use X402\Client\SpendingLimits;
use X402\Exceptions\NoPayableOfferException;
use X402\Exceptions\X402Exception;
use X402\Schemes\Evm\Eip712Hasher;
use X402\Schemes\Evm\SignatureVerifier;
use X402\Support\JsonReader;

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function signerOffer(array $changes = []): array
{
    return [
        'scheme' => 'exact',
        'network' => 'eip155:84532',
        'amount' => '10000',
        'asset' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e',
        'payTo' => '0x00000000000000000000000000000000000000ff',
        'maxTimeoutSeconds' => 60,
        'extra' => ['name' => 'USDC', 'version' => '2'],
        ...$changes,
    ];
}

/**
 * @param  list<mixed>  $offers
 */
function signerChallenge(array $offers): Response
{
    return new Response(402, ['PAYMENT-REQUIRED' => base64_encode(json_encode(['x402Version' => 2, 'accepts' => $offers], JSON_THROW_ON_ERROR))]);
}

function challengeSigner(SpendingLimits $limits = new SpendingLimits()): ChallengeSigner
{
    return new ChallengeSigner(new PrivateKeyWallet('0x' . str_repeat('b', 64)), $limits);
}

it('returns the request with a payment that recovers to the wallet', function (): void {
    $signed = challengeSigner()->answer(new Request('POST', 'https://a.test/p', ['X-Own' => 'kept'], 'body'), signerChallenge([signerOffer()]));
    $authorization = JsonReader::array($signed->signature->payload, 'authorization');

    $digest = (new Eip712Hasher())->digest(
        ['name' => 'USDC', 'version' => '2', 'chainId' => 84532, 'verifyingContract' => '0x036CbD53842c5426634e7929541eC2318f3dCF7e'],
        [
            'from' => JsonReader::string($authorization, 'from'),
            'to' => JsonReader::string($authorization, 'to'),
            'value' => JsonReader::string($authorization, 'value'),
            'validAfter' => JsonReader::string($authorization, 'validAfter'),
            'validBefore' => JsonReader::string($authorization, 'validBefore'),
            'nonce' => JsonReader::string($authorization, 'nonce'),
        ],
    );

    expect(JsonReader::int($authorization, 'validBefore') - JsonReader::int($authorization, 'validAfter'))->toBe($signed->challenge->maxTimeoutSeconds + 5)
        ->and($signed->signature->x402Version)->toBe(2)
        ->and($signed->challenge->amount)->toBe('10000')
        ->and($signed->request->getMethod())->toBe('POST')
        ->and($signed->request->getHeaderLine('X-Own'))->toBe('kept')
        ->and((string) $signed->request->getBody())->toBe('body')
        ->and($signed->request->getHeaderLine('PAYMENT-SIGNATURE'))->toBe($signed->signature->toHeader())
        ->and(strtolower((new SignatureVerifier())->recover($digest, JsonReader::string($signed->signature->payload, 'signature'))))
        ->toBe(strtolower((new PrivateKeyWallet('0x' . str_repeat('b', 64)))->address()));
});

it('sends the offer back exactly as the server wrote it', function (): void {
    // Unknown fields, empty objects and number notation all have to survive:
    // the reference server compares the offer field by field.
    $offer = '{"scheme":"exact","network":"eip155:84532","amount":"10000","asset":"0x036CbD53842c5426634e7929541eC2318f3dCF7e","payTo":"0x00000000000000000000000000000000000000ff","maxTimeoutSeconds":60,"unknown":{"empty":{},"list":[],"ratio":0.1,"none":null},"extra":{"name":"USDC","version":"2","custom":{}}}';
    $response = new Response(402, ['PAYMENT-REQUIRED' => base64_encode('{"x402Version":2,"accepts":[' . $offer . ']}')]);

    $header = challengeSigner()->answer(new Request('GET', 'https://a.test/p'), $response)->request->getHeaderLine('PAYMENT-SIGNATURE');

    expect((string) base64_decode($header, true))->toContain('"accepted":' . $offer);
});

it('sends the extensions of the server back', function (): void {
    $extensions = '{"retry":{"info":{"token":"abc","empty":{}},"schema":{"type":"object","properties":{}}}}';
    $challenge = json_encode(['x402Version' => 2, 'accepts' => [signerOffer()], 'extensions' => json_decode($extensions)], JSON_THROW_ON_ERROR);

    $answer = challengeSigner()->answer(new Request('GET', 'https://shop.test/premium'), new Response(402, ['PAYMENT-REQUIRED' => base64_encode($challenge)]));

    expect((string) base64_decode($answer->request->getHeaderLine('PAYMENT-SIGNATURE'), true))->toContain('"extensions":' . $extensions);
});

it('signs the first offer it can sign within the limits', function (): void {
    $signed = challengeSigner()->answer(new Request('GET', 'https://a.test/p'), signerChallenge([
        'not an object',
        signerOffer(['payTo' => null]),
        signerOffer(['scheme' => 'upto']),
        signerOffer(['extra' => ['assetTransferMethod' => 'permit2', 'name' => 'USDC', 'version' => '2']]),
        signerOffer(['network' => 'solana:EtWTRABZaYq6iMfeYKouRu166VU2xqa1']),
        signerOffer(['payTo' => '0xshort']),
        signerOffer(['payTo' => '0x00000000000000000000000000000000000000ff' . "\n"]),
        signerOffer(['asset' => '0X036CbD53842c5426634e7929541eC2318f3dCF7e']),
        signerOffer(['maxTimeoutSeconds' => -100]),
        signerOffer(['maxTimeoutSeconds' => 0]),
        signerOffer(['maxTimeoutSeconds' => PHP_INT_MAX]),
        signerOffer(['maxTimeoutSeconds' => 86401]),
        signerOffer(['amount' => '1000001']),
        signerOffer(['amount' => '20000']),
        signerOffer(['amount' => '1']),
    ]));

    expect($signed->challenge->amount)->toBe('20000')
        ->and($signed->signature->accepted?->amount)->toBe('20000');
});

it('names the reason for every refused offer', function (): void {
    expect(fn (): SignedRetry => challengeSigner()->answer(new Request('GET', 'https://a.test/p'), signerChallenge([
        signerOffer(['scheme' => 'upto']),
        signerOffer(['amount' => '1000001']),
    ])))->toThrow(function (NoPayableOfferException $exception): void {
        expect($exception->refusals)->toHaveCount(2)
            ->and($exception->refusals[0])->toContain('cannot sign scheme "upto"')
            ->and($exception->refusals[1])->toContain('above the maximum')
            ->and($exception->getMessage())->toContain('cannot sign scheme "upto"')->toContain('above the maximum');
    });
});

it('does not sign for a payment flow it does not know', function (mixed $flow): void {
    challengeSigner()->answer(new Request('GET', 'https://a.test/p'), signerChallenge([
        signerOffer(['extra' => ['name' => 'USDC', 'version' => '2', 'paymentFlow' => $flow]]),
    ]));
})->with(['escrow', 'Upfront', '', 1, true, [['upfront']]])->throws(NoPayableOfferException::class, 'cannot pay with payment flow');

it('prefers an offer that charges after the page is delivered', function (): void {
    $extra = ['name' => 'USDC', 'version' => '2'];
    $upfront = signerOffer(['amount' => '1', 'extra' => [...$extra, 'paymentFlow' => 'upfront']]);
    $secondUpfront = signerOffer(['amount' => '2', 'extra' => [...$extra, 'paymentFlow' => 'upfront']]);
    $authorization = signerOffer(['amount' => '3', 'extra' => [...$extra, 'paymentFlow' => 'authorization']]);
    $tooExpensive = signerOffer(['amount' => '1000001']);

    $paid = static fn (array ...$offers): string => challengeSigner()
        ->answer(new Request('GET', 'https://a.test/p'), signerChallenge(array_values($offers)))
        ->challenge->amount;

    expect($paid($upfront, $authorization))->toBe('3')
        ->and($paid($upfront, signerOffer()))->toBe('10000')
        ->and($paid($upfront, $secondUpfront, $tooExpensive))->toBe('1');
});

it('does not sign for an unknown token with the name of USDC', function (): void {
    // The USDC domain gives a signature that this token refuses.
    $token = signerOffer(['asset' => '0x' . str_repeat('a', 40), 'extra' => []]);

    challengeSigner(SpendingLimits::none())->answer(new Request('GET', 'https://a.test/p'), signerChallenge([$token]));
})->throws(NoPayableOfferException::class, 'EIP-712 domain unresolved');

it('pays another token that is listed and names its domain', function (): void {
    $token = '0x' . str_repeat('a', 40);
    $limits = new SpendingLimits(tokens: ['base-sepolia' => [$token => '10000']]);

    $signed = challengeSigner($limits)->answer(
        new Request('GET', 'https://a.test/p'),
        signerChallenge([signerOffer(['asset' => $token, 'extra' => ['name' => 'Other', 'version' => '1']])]),
    );

    expect($signed->challenge->asset)->toBe($token);
});

it('answers a v1 server from the body, without accepted', function (): void {
    $offer = signerOffer(['network' => 'base-sepolia', 'maxAmountRequired' => '10000']);
    unset($offer['amount']);

    $signed = challengeSigner()->answer(
        new Request('GET', 'https://a.test/p'),
        new Response(402, [], json_encode(['x402Version' => 1, 'accepts' => [$offer]], JSON_THROW_ON_ERROR)),
    );

    expect($signed->signature->x402Version)->toBe(1)
        ->and($signed->request->hasHeader('X-PAYMENT'))->toBeTrue()
        ->and($signed->signature->network)->toBe('base-sepolia')
        ->and($signed->signature->accepted)->toBeNull()
        ->and($signed->signature->acceptedAsSent)->toBeNull();
});

it('rejects a 402 that is not a challenge', function (string $body): void {
    challengeSigner()->answer(new Request('GET', 'https://a.test/p'), new Response(402, [], $body));
})->with([['[]'], ['null'], ['"text"'], ['{}'], ['{"accepts":{}}'], ['{"accepts":[]}']])->throws(X402Exception::class, 'no challenges');

it('does not sign for a network name with leading zeros', function (): void {
    // `eip155:084532` gives the same signature as `eip155:84532`, but the limits do not know it.
    challengeSigner(new SpendingLimits(maxUsd: '0.25', anyToken: true))->answer(
        new Request('GET', 'https://a.test/p'),
        signerChallenge([signerOffer(['network' => 'eip155:084532', 'amount' => '50000000000'])]),
    );
})->throws(NoPayableOfferException::class);

it('skips an offer with a number that JSON cannot carry back', function (): void {
    $offers = '[{"scheme":"exact","ratio":1e999},' . json_encode(signerOffer(), JSON_THROW_ON_ERROR) . ']';
    $response = new Response(402, ['PAYMENT-REQUIRED' => base64_encode('{"x402Version":2,"accepts":' . $offers . '}')]);

    expect(challengeSigner()->answer(new Request('GET', 'https://a.test/p'), $response)->challenge->amount)->toBe('10000');
});

it('signs a payment that stays valid for one day at most, also without spending limits', function (): void {
    $signer = challengeSigner(SpendingLimits::none());
    $answer = static fn (int $seconds): SignedRetry => $signer->answer(new Request('GET', 'https://a.test/p'), signerChallenge([signerOffer(['maxTimeoutSeconds' => $seconds])]));

    expect($answer(86400)->challenge->maxTimeoutSeconds)->toBe(86400)
        ->and(static fn (): SignedRetry => $answer(86401))->toThrow(NoPayableOfferException::class, 'maxTimeoutSeconds 86401');
});
