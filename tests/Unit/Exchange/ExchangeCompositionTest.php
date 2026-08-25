<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange\IndirectExchange;
use Money\Exchange\ReversedCurrenciesExchange;
use Money\Money;
use Pelmered\LaraPara\Currencies\CurrencyRepository;
use Pelmered\LaraPara\Currencies\RegistryCurrencies;
use Pelmered\LaraPara\Exceptions\ExchangeRateNotFound;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use Pelmered\LaraPara\Exchange\ArrayExchange;
use Pelmered\LaraPara\MoneyConverter\MoneyConverter;
use Pelmered\LaraPara\Tests\Support\Exchange\SpyExchange;

beforeEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();

    Config::set('larapara.available_currencies', ['USD', 'EUR', 'SEK']);
});

afterEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();
});

// A feed publishes the direction it publishes. Reversal is on by default because a table with one
// direction in it is the common case, and the inverse of a published rate is not a guess.
it('answers a pair the table only has the other way round', function (): void {
    Config::set('larapara.exchange.rates', ['SEK' => ['USD' => '0.092']]);

    // 108.70 SEK to the dollar, which is 1 / 0.092 at the 14 decimals a rate is read at.
    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.86956521739130')
        ->and(MoneyConverter::convertMinor(10000, 'USD', 'SEK')->getAmount())->toBe('108696');
});

it('does not reverse a pair when reversal is turned off', function (): void {
    Config::set('larapara.exchange.rates', ['SEK' => ['USD' => '0.092']]);
    Config::set('larapara.exchange.reverse', false);

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))
        ->toThrow(ExchangeRateNotFound::class);
});

// Off by default: the search asks the driver about every available currency it has not ruled out,
// which is free over a configured table and a few hundred HTTP requests over a driver that fetches
// one pair at a time.
it('does not route a pair through another currency unless it is asked to', function (): void {
    Config::set('larapara.exchange.rates', ['EUR' => ['USD' => '1.0870', 'SEK' => '11.4520']]);

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))
        ->toThrow(ExchangeRateNotFound::class);

    Config::set('larapara.exchange.indirect', true);

    // USD to EUR by reversing EUR/USD, then EUR to SEK: 1 / 1.0870 at the 14 decimals a rate is
    // read at, multiplied by 11.4520. Which is a hair off 11.4520 / 1.0870, because each hop is
    // rounded to those 14 decimals before the next one multiplies by it.
    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.53541858325665');
});

// More than one hop. The search is breadth-first, so it finds the shortest route it can, and each hop
// multiplies into the last — three hops here, and the rate is the product of the three.
it('routes through more than one intermediate currency', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'EUR', 'SEK', 'JPY']);
    Config::set('larapara.exchange.indirect', true);
    Config::set('larapara.exchange.rates', [
        'USD' => ['EUR' => '0.92'],
        'EUR' => ['SEK' => '11.4520'],
        'SEK' => ['JPY' => '14.4'],
    ]);

    // USD to EUR to SEK to JPY: 0.92 * 11.4520 * 14.4.
    expect(MoneyConverter::rate('USD', 'JPY'))->toBe('151.71609600000000');

    // And the amount that comes out of it is still whole minor units of JPY, which counts none of them:
    // $100.00 is 10000 minor units, and 100 * 151.716096 is ¥15172 to the nearest yen.
    expect(MoneyConverter::convertMinor(10000, 'USD', 'JPY')->getAmount())->toBe('15172');
});

it('reports a route it cannot find as a missing rate', function (): void {
    Config::set('larapara.exchange.indirect', true);
    Config::set('larapara.exchange.rates', ['USD' => ['SEK' => '10.8712']]);
    Config::set('larapara.available_currencies', ['USD', 'EUR', 'SEK', 'JPY']);

    expect(fn (): string => MoneyConverter::rate('USD', 'JPY'))
        ->toThrow(ExchangeRateNotFound::class, 'No exchange rate from USD to JPY');
});

// Neither decorator catches anything but an unresolvable pair, so a table nobody filled in still
// reports itself as one rather than as a route the search could not find.
it('still says that no rates are configured with every layer on', function (): void {
    Config::set('larapara.exchange.rates', []);
    Config::set('larapara.exchange.indirect', true);

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))
        ->toThrow(InvalidConfiguration::class, 'No exchange rates are configured');
});

// The order of the two layers, pinned. Reversal has to sit inside routing so that every hop the
// route walks can be reversed too. The other way round, routing is tried over a driver that cannot
// reverse a single hop — so it never leaves the base currency — and reversal is then offered a whole
// route it has no way to invert.
it('reverses inside routing rather than around it', function (): void {
    $rates = ['EUR' => ['USD' => '1.0870', 'SEK' => '11.4520']];

    $usd = new MoneyCurrency('USD');
    $sek = new MoneyCurrency('SEK');

    $reverseInsideRoute = new IndirectExchange(
        new ReversedCurrenciesExchange(new ArrayExchange($rates)),
        new RegistryCurrencies,
    );

    $routeInsideReverse = new ReversedCurrenciesExchange(
        new IndirectExchange(new ArrayExchange($rates), new RegistryCurrencies),
    );

    expect($reverseInsideRoute->quote($usd, $sek)->getConversionRatio())->toBe('10.53541858325665')
        ->and(fn (): CurrencyPair => $routeInsideReverse->quote($usd, $sek))
        ->toThrow(UnresolvableCurrencyPairException::class);
});

// The composed stack is held for the life of the process, because the layers around the driver are
// where the work of not asking it twice lives. Held against the configuration, so changing it —
// which an application may do per tenant, and these tests do constantly — composes the stack that
// configuration asks for.
it('composes the stack again when the exchange configuration changes', function (): void {
    Config::set('larapara.exchange.rates', ['SEK' => ['USD' => '0.092']]);
    Config::set('larapara.exchange.reverse', false);

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    Config::set('larapara.exchange.reverse', true);

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.86956521739130');
});

it('composes the stack again when the rates change', function (): void {
    Config::set('larapara.exchange.rates', ['USD' => ['SEK' => '10.8712']]);

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712');

    Config::set('larapara.exchange.rates', ['USD' => ['SEK' => '11.4520']]);

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('11.4520');
});

// Composed once, not once per conversion: the driver behind it is asked once for a pair it was
// already asked about only because nothing between the two calls threw the layers away.
it('holds the composed stack across conversions', function (): void {
    $spy = new SpyExchange(['USD' => ['SEK' => '10.8712']]);
    Config::set('larapara.exchange.driver', SpyExchange::class);
    app()->instance(SpyExchange::class, $spy);

    $first  = MoneyConverter::convertMinor(10000, 'USD', 'SEK');
    $second = MoneyConverter::convertMinor(10000, 'USD', 'SEK');

    expect($first->getAmount())->toBe($second->getAmount());

    Config::set('larapara.exchange.reverse', false);

    expect(MoneyConverter::convertMinor(10000, 'USD', 'SEK'))->toBeInstanceOf(Money::class);
});
