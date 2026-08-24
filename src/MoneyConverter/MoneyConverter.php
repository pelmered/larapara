<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\MoneyConverter;

use Money\Converter;
use Money\Currency as MoneyCurrency;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use Money\Money;
use Pelmered\LaraPara\Currencies\Currency;
use Pelmered\LaraPara\Currencies\RegistryCurrencies;
use Pelmered\LaraPara\Enum\RoundingMode;
use Pelmered\LaraPara\Exceptions\ExchangeRateNotFound;
use Pelmered\LaraPara\Exceptions\InvalidAmount;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use Pelmered\LaraPara\Exceptions\UnsupportedCurrency;
use Pelmered\LaraPara\Exchange\ArrayExchange;
use Pelmered\LaraPara\MoneyFormatter\MoneyFormatter;
use PhpStaticAnalysis\Attributes\Returns;
use PhpStaticAnalysis\Attributes\Throws;

/**
 * Converts an amount from one currency into another, through the configured exchange.
 *
 * Static and stateless like MoneyFormatter, and explicit like it: a conversion happens where it is
 * asked for, never on the way into or out of a column. An amount is stored in the currency it was
 * charged in, and converting it to what a reader wants to see is a display decision made at the
 * point of display.
 *
 * Both currencies of every call are resolved through the registry with Currency::fromCode(), so one
 * this application does not support is refused here, rather than converted into and then refused by
 * everything downstream.
 */
class MoneyConverter
{
    /**
     * Converts an amount into another currency.
     *
     * The rate is scaled by the difference in minor units between the two currencies, so the amount
     * that comes back is in whole minor units of the currency it landed in: a rate of 157 for
     * USD/JPY turns 10000 minor units ($100.00) into 15700 (¥15700), not into 1570000.
     */
    #[Throws(ExchangeRateNotFound::class)]
    #[Throws(InvalidConfiguration::class)]
    #[Throws(UnsupportedCurrency::class)]
    public static function convert(
        Money $money,
        Currency|MoneyCurrency|\Stringable|string $to,
        ?RoundingMode $roundingMode = null,
    ): Money {
        $baseCurrency    = Currency::fromCode($money->getCurrency()->getCode());
        $counterCurrency = Currency::fromCode((string) $to);

        // Validated before this, not after: converting a currency to itself is still a conversion
        // between two currencies this application has to support, and USD to USD with USD left out
        // of `available_currencies` is a mistake rather than a no-op.
        if ($baseCurrency->equals($counterCurrency)) {
            return $money;
        }

        try {
            return static::converter()->convert(
                $money,
                $counterCurrency->toMoneyCurrency(),
                ($roundingMode ?? static::defaultRoundingMode())->toMoney(),
            );
        } catch (UnresolvableCurrencyPairException $unresolvableCurrencyPairException) {
            throw ExchangeRateNotFound::forPair(
                $baseCurrency->getCode(), $counterCurrency->getCode(), $unresolvableCurrencyPairException,
            );
        }
    }

    /**
     * The same conversion from an amount in minor units, which is what a column holds.
     */
    #[Throws(ExchangeRateNotFound::class)]
    #[Throws(InvalidAmount::class)]
    #[Throws(InvalidConfiguration::class)]
    #[Throws(UnsupportedCurrency::class)]
    public static function convertMinor(
        int|string $amount,
        Currency|MoneyCurrency|\Stringable|string $from,
        Currency|MoneyCurrency|\Stringable|string $to,
        ?RoundingMode $roundingMode = null,
    ): Money {
        $money = new Money(
            MoneyFormatter::toMinorUnits($amount),
            Currency::fromCode((string) $from)->toMoneyCurrency(),
        );

        return static::convert($money, $to, $roundingMode);
    }

    /**
     * The rate between two currencies as the exchange publishes it, which is a rate between the
     * currencies themselves: 157 for USD/JPY, the number a person would read off a board.
     *
     * Not the number convert() multiplies an amount by — that one is this rate scaled by the
     * difference in minor units between the two currencies, 1.57 for USD/JPY, and it is a ratio
     * between two counts of minor units rather than between two currencies.
     */
    #[Returns('numeric-string')]
    #[Throws(ExchangeRateNotFound::class)]
    #[Throws(InvalidConfiguration::class)]
    #[Throws(UnsupportedCurrency::class)]
    public static function rate(
        Currency|MoneyCurrency|\Stringable|string $from,
        Currency|MoneyCurrency|\Stringable|string $to,
    ): string {
        $baseCurrency    = Currency::fromCode((string) $from);
        $counterCurrency = Currency::fromCode((string) $to);

        if ($baseCurrency->equals($counterCurrency)) {
            return '1';
        }

        try {
            return static::exchange()->quote(
                $baseCurrency->toMoneyCurrency(),
                $counterCurrency->toMoneyCurrency(),
            )->getConversionRatio();
        } catch (UnresolvableCurrencyPairException $unresolvableCurrencyPairException) {
            throw ExchangeRateNotFound::forPair(
                $baseCurrency->getCode(), $counterCurrency->getCode(), $unresolvableCurrencyPairException,
            );
        }
    }

    /**
     * The registry answers both currencies' scales, rather than moneyphp's ISO list: a rate is
     * scaled by the difference between them, and ISO has no scale for a crypto currency and the
     * wrong one for a currency a provider rescaled.
     */
    protected static function converter(): Converter
    {
        return new Converter(new RegistryCurrencies, static::exchange());
    }

    /**
     * The configured exchange, resolved from the container the way the currency provider is, so a
     * driver that reads rates from a table, an API client or a third-party library gets its
     * dependencies injected.
     */
    #[Throws(InvalidConfiguration::class)]
    protected static function exchange(): Exchange
    {
        $driver = (string) config('larapara.exchange.driver', ArrayExchange::class);

        $exchange = app()->make($driver);

        return $exchange instanceof Exchange
            ? $exchange
            : throw InvalidConfiguration::exchangeDriverNotAnExchange($driver);
    }

    /**
     * Configured as an enum case, which survives `config:cache` — var_export writes it back as the
     * case itself — or as the string a case is backed by, for a mode chosen in an environment file.
     */
    protected static function defaultRoundingMode(): RoundingMode
    {
        $roundingMode = config('larapara.exchange.rounding_mode', RoundingMode::HalfUp);

        return $roundingMode instanceof RoundingMode
            ? $roundingMode
            : RoundingMode::from((string) $roundingMode);
    }
}
