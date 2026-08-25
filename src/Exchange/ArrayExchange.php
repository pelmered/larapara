<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Exchange;

use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use PhpStaticAnalysis\Attributes\Param;
use PhpStaticAnalysis\Attributes\Returns;
use PhpStaticAnalysis\Attributes\Throws;
use PhpStaticAnalysis\Attributes\Type;

/**
 * A table of rates, keyed base currency then counter currency.
 *
 * The default driver, and the shape a rate written by hand or fetched by a scheduled job comes in.
 * moneyphp's own FixedExchange takes the same table and reads it verbatim, which is what this
 * replaces: it takes only `numeric-string` and moneyphp validates none of it, so `1.5` raises a
 * TypeError at construction, `(string) 0.00001` — "1.0E-5" to PHP — is accepted and throws at the
 * moment an amount is converted, and `'0'` or `'-1.5'` are accepted outright and silently convert
 * every amount to nothing or to its own negation. Every rate is checked here instead, where the
 * table is built and the mistake is still in front of whoever made it.
 */
class ArrayExchange implements Exchange
{
    /**
     * A rate as moneyphp reads one: digits, optionally a point and more digits, and nothing else.
     *
     * Its calculators run at 14 decimals and read a rate with Number::fromString(), which refuses
     * exponent notation — the notation PHP writes a small float in.
     */
    private const DECIMAL_PATTERN = '/^-?\d+(\.\d+)?$/';

    /**
     * Decimals a rate is read at, which is the scale of both bundled calculators.
     */
    private const RATE_SCALE = 14;

    #[Type('array<string, array<string, numeric-string>>')]
    private readonly array $rates;

    #[Param(rates: 'array<string, mixed>')]
    #[Throws(InvalidConfiguration::class)]
    public function __construct(array $rates = [])
    {
        $this->rates = static::validated($rates);
    }

    #[Throws(InvalidConfiguration::class)]
    #[Throws(UnresolvableCurrencyPairException::class)]
    public function quote(MoneyCurrency $baseCurrency, MoneyCurrency $counterCurrency): CurrencyPair
    {
        // An empty table is an exchange nobody configured rather than a pair nobody publishes, and
        // the two want different answers: a missing pair is what `reverse` and `indirect` are for
        // and what the rate cache remembers, while this is answered by filling the table in.
        if ($this->rates === []) {
            throw InvalidConfiguration::exchangeNotConfigured();
        }

        $baseCurrencyCode    = static::normalizeCode($baseCurrency->getCode());
        $counterCurrencyCode = static::normalizeCode($counterCurrency->getCode());

        $ratio = $this->rates[$baseCurrencyCode][$counterCurrencyCode] ?? null;

        if ($ratio === null) {
            throw UnresolvableCurrencyPairException::createFromCurrencies($baseCurrency, $counterCurrency);
        }

        return new CurrencyPair($baseCurrency, $counterCurrency, $ratio);
    }

    /**
     * The table with every code normalized and every rate checked, which is what is kept.
     */
    #[Param(rates: 'array<string, mixed>')]
    #[Returns('array<string, array<string, numeric-string>>')]
    #[Throws(InvalidConfiguration::class)]
    protected static function validated(array $rates): array
    {
        $validated = [];

        foreach ($rates as $baseCurrencyCode => $counterRates) {
            $baseCurrencyCode = static::normalizeCode((string) $baseCurrencyCode);

            // Caught rather than left to foreach, which warns and carries on over a scalar: the
            // table would then be missing the currency it appeared to configure.
            if (! is_array($counterRates)) {
                throw InvalidConfiguration::exchangeRatesNotNested($baseCurrencyCode);
            }

            foreach ($counterRates as $counterCurrencyCode => $rate) {
                $counterCurrencyCode = static::normalizeCode((string) $counterCurrencyCode);

                $validated[$baseCurrencyCode][$counterCurrencyCode] = static::ratio(
                    $baseCurrencyCode,
                    $counterCurrencyCode,
                    $rate,
                );
            }
        }

        return $validated;
    }

    #[Returns('numeric-string')]
    #[Throws(InvalidConfiguration::class)]
    protected static function ratio(string $baseCurrencyCode, string $counterCurrencyCode, mixed $rate): string
    {
        $decimal = static::asDecimal($rate);

        if ($decimal === null) {
            throw InvalidConfiguration::exchangeRateNotADecimal(
                $baseCurrencyCode, $counterCurrencyCode, static::describe($rate),
            );
        }

        if (! static::isPositive($decimal)) {
            throw InvalidConfiguration::exchangeRateNotPositive(
                $baseCurrencyCode, $counterCurrencyCode, static::describe($rate),
            );
        }

        return $decimal;
    }

    /**
     * A configured rate as the decimal moneyphp reads it as, or null where it is not one.
     *
     * A rate written as a string is kept exactly as written, since a numeric string in moneyphp *is*
     * a decimal at 14 places and the string is only how it travels: rendering `'1.00000000000001'`
     * through a double first would lose the digit a feed published deliberately. A rate written as a
     * number has already been through a double, so it is rendered at that scale — which is what
     * SwapExchange and ExchangerExchange do with a rate they read over HTTP.
     *
     * The sign is kept, so a negative rate is refused for being negative rather than for its
     * notation, and reports as such.
     */
    #[Returns('numeric-string|null')]
    protected static function asDecimal(mixed $rate): ?string
    {
        if (is_int($rate) || (is_float($rate) && is_finite($rate))) {
            $rate = sprintf('%.'.self::RATE_SCALE.'F', $rate);
        }

        if (! is_string($rate)) {
            return null;
        }

        $rate = trim($rate);

        // Numeric, and written the one way moneyphp reads: the pattern is the narrower rule of the
        // two, refusing the exponent notation is_numeric accepts and PHP writes a small float in.
        if (! is_numeric($rate) || preg_match(self::DECIMAL_PATTERN, $rate) !== 1) {
            return null;
        }

        return $rate;
    }

    /**
     * Read off the digits rather than through a float, so a rate written with more digits than a
     * double holds is still judged exactly — and so a positive float too small to survive being
     * rendered at 14 places, which is a zero rate by the time moneyphp reads it, is caught here.
     */
    protected static function isPositive(string $decimal): bool
    {
        return ! str_starts_with($decimal, '-') && preg_match('/[1-9]/', $decimal) === 1;
    }

    /**
     * The rate as it was configured, for the message that refuses it: a float is written the way PHP
     * writes it, so a rate given as 0.00001 is reported as the 1.0E-5 that is the reason it failed.
     */
    protected static function describe(mixed $rate): string
    {
        return is_scalar($rate) ? var_export($rate, true) : get_debug_type($rate);
    }

    protected static function normalizeCode(string $currencyCode): string
    {
        return strtoupper(trim($currencyCode));
    }
}
