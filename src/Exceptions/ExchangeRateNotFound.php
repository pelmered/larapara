<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Exceptions;

use RuntimeException;
use Throwable;

/**
 * No rate between two currencies the exchange was asked about.
 *
 * A rate that is missing is a runtime fact rather than a mistake — a feed publishes the pairs it
 * publishes — so this is what a conversion fails with, and it is this package's own exception rather
 * than moneyphp's UnresolvableCurrencyPairException so that an application catches one type whatever
 * driver is behind the exchange. The original is chained: it carries which of the composed layers
 * gave up.
 */
class ExchangeRateNotFound extends RuntimeException
{
    public static function forPair(string $baseCurrencyCode, string $counterCurrencyCode, ?Throwable $previous = null): self
    {
        return new self(
            'No exchange rate from '.$baseCurrencyCode.' to '.$counterCurrencyCode.'. The configured '
            .'exchange has no such pair, and neither reversing it nor routing it through another '
            .'currency found one. Add the pair to `larapara.exchange.rates`, or turn on '
            .'`larapara.exchange.reverse` or `larapara.exchange.indirect`.',
            previous: $previous
        );
    }
}
