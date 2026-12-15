<?php

declare(strict_types=1);

namespace X402\Exceptions;

/**
 * The server asks for a payment, but the client may not or cannot pay any of
 * its offers. Nothing was signed.
 */
final class NoPayableOfferException extends X402Exception
{
    /**
     * @param  list<string>  $refusals  Why each offer was refused, in the server's order.
     */
    public function __construct(public readonly array $refusals)
    {
        parent::__construct('No offer can be paid. ' . implode(' ', $refusals));
    }
}
