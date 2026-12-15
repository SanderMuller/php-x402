<?php

declare(strict_types=1);

namespace X402\Facilitator;

/**
 * Discriminator on `PaymentOutcome` — drives the `match` adopters write
 * inside their `DispatchingFacilitator` `onOutcome` closure.
 *
 * `SettleSucceeded` is the only "happy path" kind. `SettlePending` is
 * neither a success nor a failure, and has no `reason`. Everything else is
 * a rejection or transport error and carries a `reason` string.
 *
 * **Forward-compat:** new cases may be added in any minor version.
 * Adopters writing `match ($outcome->kind) { ... }` SHOULD
 * include a `default` arm — exhaustive matches without a default
 * will `UnhandledMatchError` on upgrade. The string backing is
 * stable: a kind's string value never changes once introduced, so
 * serialised event payloads / DB columns / log lines stay forward
 * compatible.
 */
enum PaymentOutcomeKind: string
{
    public const string REASON_PREFIX_VERIFY_ERROR = 'verify-error: ';

    public const string REASON_PREFIX_SETTLE_ERROR = 'settle-error: ';

    case VerifyRejected = 'verify-rejected';

    case VerifyError = 'verify-error';

    case SettleSucceeded = 'settle-succeeded';

    /**
     * Async-settlement in flight. `PaymentOutcome::$settle` carries a
     * `SettleResult` with `success=false` and a non-empty `tracker`. Its
     * `transaction` is set when the facilitator already sent it. `reason`
     * is null — pending is not a failure.
     */
    case SettlePending = 'settle-pending';

    case SettleFailed = 'settle-failed';

    case SettleError = 'settle-error';
}
