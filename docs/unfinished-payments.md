# Unfinished payments

With a `pendingPayments` store, `PaymentEnforcer` lets a buyer send the same payment again when it stopped halfway. This page shows what each side sees. See the [README](../README.md#unfinished-payments) for the setup.

## What the buyer gets

| What happened | Answer | Same payment sent again |
|---|---|---|
| Settlement pending | 202, with the transaction in the body and in `PAYMENT-RESPONSE` | 200 when the transaction confirmed, 202 while that is not known, 400 when it failed |
| Facilitator failed | The `FacilitatorException` reaches your error handler | Verified or settled again. 400 when that fails and the buyer may already have paid |
| Your handler failed | Its own answer or exception. The buyer is not charged | Verified again, and settled when your handler succeeds |

The content is delivered once. Solana, Stellar and ERC-7710 payments have no nonce that `PaymentEnforcer` can claim, so for those only the facilitator can refuse a payment that is used twice.

`Psr16PendingPaymentStore` reads and deletes an entry in two steps, so two requests at the same moment can both get the content. Implement `PendingPaymentStoreContract` with Redis `GETDEL` if that matters for your content.

A pending payment is already public on chain. When the client sent the `extensions` of the challenge back, nobody else can finish it: they hold a random token. Protocol v2 requires clients to do that. When a client does not, or uses protocol v1, somebody else can send its payment first and get the content. For Solana, Stellar and ERC-7710, the facilitator must also refuse a payment that is used twice.

## Charged without the content

Set the timeout of the facilitator's HTTP client longer than a settlement takes. In these cases a buyer can be charged without getting the content, so check the transaction on chain before you refund:

- The facilitator settled after your client gave up. The second attempt gets a 400 with the facilitator's reason, not a 402, so clients do not pay again by themselves. After an earlier 202 it stays a 202, until the hour is over.
- Somebody copied the payment from the facilitator's transaction and submitted it first. The buyer is charged, and the facilitator reports a failed transaction or a used nonce. The buyer gets a 400 that names the payer. A 402 only follows when the facilitator refused the payment before it sent a transaction.
- The worker was killed during the settlement. The second attempt gets a 400 that names the payer and the nonce, so both sides can find the payment on chain.
- The connection was lost after the settlement, or the buyer sent the payment again while the first request was still running. The second attempt gets a 400. With [`PaymentResponseCache`](../README.md#response-cache-idempotency), the buyer gets the content by sending the payment again when the first request is done.
- Your handler failed after a payment that was pending or unanswered before. The buyer can send the same payment again and is not charged twice, until the hour is over.

## Send the same payment again

`PayingClient` signs a new payment on every call, so do not call it again after a 202, a 5xx or a timeout. Use `ChallengeSigner` with your own HTTP client:

```php
use Psr\Http\Client\NetworkExceptionInterface;
use X402\Client\ChallengeSigner;

$response = $http->sendRequest($request);

if ($response->getStatusCode() === 402) {
    $signed = (new ChallengeSigner($wallet, $limits))->answer($request, $response);

    $timedOut = false;

    for ($attempt = 0; $attempt < 10; $attempt++) {
        try {
            $response = $http->sendRequest($signed->request);
            $status = $response->getStatusCode();

            // After a timeout, a 400 can mean that the first request still runs.
            if ($status !== 202 && $status < 500 && ! ($status === 400 && $timedOut)) {
                break;
            }
        } catch (NetworkExceptionInterface) {
            // The server may have the payment. Send the same one again.
            $timedOut = true;
        }

        sleep(3);
    }
}
```
