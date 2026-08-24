<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\MoneyConverter;

use Illuminate\Support\Facades\Config;
use Money\Converter;
use Money\Currency as MoneyCurrency;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use Money\Exchange\IndirectExchange;
use Money\Exchange\ReversedCurrenciesExchange;
use Money\Money;
use Pelmered\LaraPara\Currencies\Currency;
use Pelmered\LaraPara\Currencies\RegistryCurrencies;
use Pelmered\LaraPara\Enum\RoundingMode;
use Pelmered\LaraPara\Exceptions\ExchangeRateNotFound;
use Pelmered\LaraPara\Exceptions\InvalidAmount;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use Pelmered\LaraPara\Exceptions\UnsupportedCurrency;
use Pelmered\LaraPara\Exchange\ArrayExchange;
use Pelmered\LaraPara\Exchange\CachedExchange;
use Pelmered\LaraPara\Exchange\MemoizedExchange;
use Pelmered\LaraPara\MoneyFormatter\MoneyFormatter;
use PhpStaticAnalysis\Attributes\Returns;
use PhpStaticAnalysis\Attributes\Throws;
use PhpStaticAnalysis\Attributes\Type;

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
     * The exchange as this process last composed it, and the configuration it was composed from.
     *
     * Held rather than rebuilt per call because the layers around the driver are where the work of
     * not asking it twice lives: the rate cache and the per-request memo both keep state, and a
     * stack rebuilt per conversion would throw that state away on every one of them.
     *
     * Not a container singleton, which would freeze the configuration at whatever it was the first
     * time an amount was converted. Compared against the configuration it was composed from
     * instead — the same shape CurrencyRepository holds its currency list against — so an
     * application that rewrites its rates, or a tenant with rates of its own, is answered with the
     * exchange it now configures.
     */
    private static ?Exchange $memo = null;

    #[Type('list<mixed>|null')]
    private static ?array $memoConfig = null;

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
     * Drops the memoized exchange, so the next conversion composes it again.
     *
     * The memo notices the exchange configuration changing on its own, which is what an application
     * rewriting its rates or a tenant with rates of its own is answered by. This is for the one
     * thing that comparison cannot see: a driver rebound in the container behind configuration that
     * did not change. It does not clear cached rates — those expire on their own, which is why
     * `money:clear` has nothing to do with them.
     */
    public static function clearMemo(): void
    {
        self::$memo       = null;
        self::$memoConfig = null;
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

    #[Throws(InvalidConfiguration::class)]
    protected static function exchange(): Exchange
    {
        $memoConfig = static::memoConfig();

        if (self::$memo instanceof Exchange && self::$memoConfig === $memoConfig) {
            return self::$memo;
        }

        $exchange = static::compose();

        self::$memoConfig = $memoConfig;

        return self::$memo = $exchange;
    }

    /**
     * The configuration the exchange is composed from, which is what makes a memoized one stale.
     *
     * The whole block, rather than the keys the composition reads: a rate table the driver was built
     * from is as much part of the exchange as the flags around it, and a key added here later is one
     * a memo built before it would have missed.
     */
    #[Returns('list<mixed>')]
    protected static function memoConfig(): array
    {
        return [Config::get('larapara.exchange')];
    }

    /**
     * The driver with the layers the configuration asks for around it.
     *
     * The nesting carries weight. Reversal sits inside routing, so that every hop the route walks
     * can be reversed too: a table with only EUR/USD and EUR/SEK in it answers USD/SEK this way
     * round — USD to EUR by reversing EUR/USD, then EUR to SEK — and answers nothing at all the
     * other way round, where routing is tried over a driver that cannot reverse a single hop and
     * reversal is then offered a whole route it has no way to invert.
     *
     * Both caching layers sit inside both of those, so what they keep is what the driver said rather
     * than what a reversal or a route made of it: a rate cached per pair is a rate whichever way it
     * was asked for, and a route recomputed from cached hops costs nothing to recompute.
     */
    #[Throws(InvalidConfiguration::class)]
    protected static function compose(): Exchange
    {
        // Directly around the driver, under every other layer and whether or not the rate cache is
        // on: the driver is the expensive one, and one layer up the route search asks about the same
        // pair more than once on its own.
        $exchange = new MemoizedExchange(static::driver());

        if (Config::get('larapara.exchange.cache.enabled', true)) {
            $store = Config::get('larapara.exchange.cache.store');

            $exchange = new CachedExchange(
                $exchange,
                is_string($store) ? $store : null,
                Config::get('larapara.exchange.cache.ttl', CachedExchange::DEFAULT_TTL),
            );
        }

        if (Config::get('larapara.exchange.reverse', true)) {
            $exchange = new ReversedCurrenciesExchange($exchange);
        }

        // Off by default. The search asks the driver about every available currency it has not ruled
        // out, which is free over a configured table and a few hundred HTTP requests over a driver
        // that fetches one pair at a time.
        if (Config::get('larapara.exchange.indirect', false)) {
            return new IndirectExchange($exchange, new RegistryCurrencies);
        }

        return $exchange;
    }

    /**
     * The configured driver, resolved from the container the way the currency provider is, so one
     * that reads rates from a table, an API client or a third-party library gets its dependencies
     * injected.
     */
    #[Throws(InvalidConfiguration::class)]
    protected static function driver(): Exchange
    {
        $driver = (string) Config::get('larapara.exchange.driver', ArrayExchange::class);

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
        $roundingMode = Config::get('larapara.exchange.rounding_mode', RoundingMode::HalfUp);

        return $roundingMode instanceof RoundingMode
            ? $roundingMode
            : RoundingMode::from((string) $roundingMode);
    }
}
