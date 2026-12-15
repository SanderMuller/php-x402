<?php

declare(strict_types=1);

namespace X402\Server;

use X402\Facilitator\SettleResult;
use X402\Support\JsonReader;

/**
 * How far `PaymentEnforcer` got with a payment, so it can continue when the
 * buyer sends the same payment again.
 *
 * @internal
 */
final readonly class UnfinishedPayment
{
    /**
     * Counts from the first attempt. A payment that was never sent to settle
     * can end earlier, because an expired authorization is refused.
     */
    private const int RESEND_WINDOW_SECONDS = 3600;

    private function __construct(
        public int $keepUntil,
        public bool $isResend = false,
        /** The last known settlement: pending with a transaction, or successful. */
        public ?SettleResult $settlement = null,
        /**
         * An attempt to settle ended without an answer, so the buyer may have
         * been charged by a transaction nobody here knows about.
         */
        public bool $isAnswerLost = false,
        /** From the verification. The facilitator can leave it out of the settlement. */
        public ?string $payer = null,
    ) {}

    public static function start(): self
    {
        return new self(keepUntil: time() + self::RESEND_WINDOW_SECONDS);
    }

    /**
     * An earlier attempt sent this payment to be settled, so the buyer may
     * have been charged.
     */
    public function isSubmitted(): bool
    {
        return $this->isAnswerLost || $this->settlement instanceof SettleResult;
    }

    public function withPayer(?string $payer): self
    {
        return new self($this->keepUntil, $this->isResend, $this->settlement, $this->isAnswerLost, $payer);
    }

    public function withLostAnswer(): self
    {
        return new self($this->keepUntil, $this->isResend, $this->settlement, true, $this->payer);
    }

    public function withSettlement(SettleResult $settlement): self
    {
        return new self($this->keepUntil, $this->isResend, $settlement, $this->isAnswerLost, $this->payer);
    }

    public function toState(): string
    {
        return json_encode([
            'keepUntil' => $this->keepUntil,
            'isAnswerLost' => $this->isAnswerLost,
            'settlement' => $this->settlement,
            'payer' => $this->payer,
        ], JSON_THROW_ON_ERROR);
    }

    public static function fromState(string $state): ?self
    {
        $data = json_decode($state, true);

        if (! is_array($data)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $settlement = JsonReader::arrayOrEmpty($data, 'settlement');

        return new self(
            keepUntil: JsonReader::int($data, 'keepUntil', default: 0),
            isResend: true,
            settlement: $settlement === [] ? null : self::settlementFrom($settlement),
            isAnswerLost: ($data['isAnswerLost'] ?? null) === true,
            payer: JsonReader::stringOrNull($data, 'payer'),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function settlementFrom(array $data): SettleResult
    {
        $transaction = JsonReader::string($data, 'transaction');
        $network = JsonReader::string($data, 'network');
        $payer = JsonReader::string($data, 'payer');

        if (($data['success'] ?? null) !== true) {
            return SettleResult::pending(
                tracker: JsonReader::stringOrNull($data, 'tracker') ?? $transaction,
                network: $network,
                payer: $payer,
                transaction: $transaction,
            );
        }

        return new SettleResult(
            success: true,
            transaction: $transaction,
            network: $network,
            payer: $payer,
            amount: JsonReader::stringOrNull($data, 'amount'),
            extensions: isset($data['extensions']) ? JsonReader::array($data, 'extensions') : null,
        );
    }
}
