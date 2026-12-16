<?php declare(strict_types=1);

namespace X402\Tests\Fixtures;

/**
 * Response bodies of a facilitator, as they come over the wire.
 */
final class FacilitatorAnswer
{
    public const string SENT_TX = '{"success":false,"errorReason":"settlement_pending","transaction":"0xabc","network":"eip155:84532","payer":"0xf"}';

    public const string SETTLED_TX = '{"success":true,"transaction":"0xabc","network":"eip155:84532","payer":"0xf"}';

    public const string REVERTED_TX = '{"success":false,"errorReason":"transaction_failed","transaction":"0xABC","network":"eip155:84532","payer":"0xf"}';

    public const string NONCE_USED = '{"success":false,"errorReason":"invalid_exact_evm_nonce_already_used","transaction":"","network":"eip155:84532","payer":"0xf"}';

    public const string REFUSED = '{"success":false,"errorReason":"invalid_exact_evm_insufficient_balance","transaction":"","network":"eip155:84532","payer":"0xf"}';

    public const string REVERTED_SECOND_TX = '{"success":false,"errorReason":"invalid_exact_evm_transaction_failed","transaction":"0xdef","network":"eip155:84532","payer":"0xf"}';

    public const string SENT_SECOND_TX = '{"success":false,"errorReason":"settlement_pending","transaction":"0xdef","network":"eip155:84532","payer":"0xf"}';

    public const string VERIFIED = '{"isValid":true,"payer":"0xf"}';
}
