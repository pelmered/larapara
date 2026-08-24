<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Exceptions;

use RuntimeException;

/**
 * A currency this configuration asks for and no provider has.
 *
 * Deliberately not an UnsupportedCurrency: that one means "the code you looked up is not one of the
 * configured currencies", and every caller that asks whether a code is supported catches it to
 * answer no. A configured code the provider does not have is the configuration itself being wrong,
 * and answering "no" to every currency in the registry is how one typo came to look like nothing
 * being supported at all.
 */
class InvalidConfiguration extends RuntimeException
{
    public static function unknownCurrency(string $currencyCode): self
    {
        return new self(
            '`larapara.available_currencies` lists "'.$currencyCode.'", which the configured currency '
            .'provider does not have. Remove it, correct it, or — for a crypto currency — set '
            .'`larapara.load_crypto_currencies` to true.'
        );
    }

    /**
     * No rates at all, which is the state a fresh installation is in: nothing was configured, rather
     * than the one pair being asked about not being published. Distinct from an unresolvable pair,
     * which is what `reverse` and `indirect` exist to answer and what the rate cache remembers — a
     * table nobody filled in is answered by filling it in.
     */
    public static function exchangeNotConfigured(): self
    {
        return new self(
            'No exchange rates are configured, so no amount can be converted. Fill in '
            .'`larapara.exchange.rates` with a table of rates, or point `larapara.exchange.driver` at '
            .'an implementation of Money\Exchange that reads them from somewhere else.'
        );
    }

    public static function exchangeDriverNotAnExchange(string $class): self
    {
        return new self(
            '`larapara.exchange.driver` names "'.$class.'", which is not an implementation of '
            .'Money\Exchange. A driver answers one currency pair at a time through '
            .'quote(Money\Currency $base, Money\Currency $counter): Money\CurrencyPair.'
        );
    }

    public static function exchangeRatesNotNested(string $baseCurrencyCode): self
    {
        return new self(
            '`larapara.exchange.rates` gives "'.$baseCurrencyCode.'" a rate directly, and a rate is '
            .'always between two currencies. Nest the counter currency under it: '
            ."['".$baseCurrencyCode."' => ['SEK' => '10.8712']]."
        );
    }

    /**
     * A rate moneyphp cannot read as the fixed-precision decimal it works in.
     *
     * Its calculators run at 14 decimals and read a rate with Number::fromString(), which refuses
     * exponent notation — so `(string) 0.00001`, which PHP writes as "1.0E-5", is a rate that is
     * accepted into the table and throws at the moment an amount is converted through it.
     */
    public static function exchangeRateNotADecimal(string $baseCurrencyCode, string $counterCurrencyCode, string $rate): self
    {
        return new self(
            'The rate '.$rate.' configured for '.$baseCurrencyCode.'/'.$counterCurrencyCode.' is not a '
            ."decimal number. Write it in full, as the string '10.8712' or the number 10.8712: a rate "
            .'is read as a decimal at 14 places, and exponent notation is refused.'
        );
    }

    /**
     * Zero and negative rates are refused here because moneyphp accepts both: Number::fromString('0')
     * and '-1.5' are valid numbers, so a table with either in it converts every amount to nothing or
     * to its own negation, with nothing anywhere to say so.
     */
    public static function exchangeRateNotPositive(string $baseCurrencyCode, string $counterCurrencyCode, string $rate): self
    {
        return new self(
            'The rate '.$rate.' configured for '.$baseCurrencyCode.'/'.$counterCurrencyCode.' is not '
            .'more than zero at the 14 decimals a rate is read at. A rate of zero converts every '
            .'amount to nothing and a negative one flips its sign, and both are accepted silently.'
        );
    }
}
