<?php

declare(strict_types=1);

use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use Pelmered\LaraPara\Exchange\ArrayExchange;

it('quotes a configured pair', function (): void {
    $pair = (new ArrayExchange(['USD' => ['SEK' => '10.8712']]))
        ->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK'));

    expect($pair->getConversionRatio())->toBe('10.8712')
        ->and($pair->getBaseCurrency()->getCode())->toBe('USD')
        ->and($pair->getCounterCurrency()->getCode())->toBe('SEK');
});

// Codes are written by hand in a config file and read off a Money built anywhere, so neither side can
// be trusted to be upper case — the currency registry normalizes both for the same reason.
it('quotes a pair however either code is cased', function (): void {
    $exchange = new ArrayExchange(['usd' => [' sek ' => '10.8712']]);

    expect($exchange->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK'))->getConversionRatio())
        ->toBe('10.8712')
        ->and($exchange->quote(new MoneyCurrency('usd'), new MoneyCurrency('sek'))->getConversionRatio())
        ->toBe('10.8712');
});

it('refuses a pair it has no rate for', function (): void {
    $exchange = new ArrayExchange(['USD' => ['SEK' => '10.8712']]);

    expect(fn (): CurrencyPair => $exchange->quote(new MoneyCurrency('SEK'), new MoneyCurrency('USD')))
        ->toThrow(UnresolvableCurrencyPairException::class)
        ->and(fn (): CurrencyPair => $exchange->quote(new MoneyCurrency('USD'), new MoneyCurrency('EUR')))
        ->toThrow(UnresolvableCurrencyPairException::class);
});

// An empty table is an exchange nobody configured, not a pair nobody publishes. The difference
// matters: an unresolvable pair is what reverse and indirect try to answer and what the rate cache
// remembers as a miss, while this is `larapara.exchange.rates` never having been filled in and wants
// to say so.
it('says that no rates are configured at all', function (): void {
    expect(fn (): CurrencyPair => (new ArrayExchange)->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK')))
        ->toThrow(InvalidConfiguration::class, 'No exchange rates are configured');
});

// A numeric string in moneyphp is a decimal at 14 places, and the string is only how it travels — so
// a rate written as one is kept exactly as written rather than rendered through a double first.
it('keeps a rate written as a string exactly as written', function (string $rate): void {
    expect((new ArrayExchange(['USD' => ['SEK' => $rate]]))
        ->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK'))
        ->getConversionRatio())->toBe(trim($rate));
})->with([
    'whole'              => ['157'],
    'four decimals'      => ['10.8712'],
    'fourteen decimals'  => ['1.00000000000001'],
    'more than a double' => ['1.234567890123456789'],
    'padded'             => ['  10.8712  '],
]);

// A rate written as a number has already been through a double, so it is rendered at the scale
// moneyphp's calculators work at — which is exactly what SwapExchange and ExchangerExchange do with
// a rate they read over HTTP.
it('renders a rate written as a number at the scale a rate is read at', function (int|float $rate, string $expected): void {
    expect((new ArrayExchange(['USD' => ['SEK' => $rate]]))
        ->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK'))
        ->getConversionRatio())->toBe($expected);
})->with([
    'int'         => [157, '157.00000000000000'],
    'float'       => [10.8712, '10.87120000000000'],
    'small float' => [0.0001, '0.00010000000000'],
]);

// moneyphp validates none of this. FixedExchange takes only `numeric-string` and raises a TypeError
// for an unquoted float; Number::fromString() refuses exponent notation, but not until an amount is
// converted; and it accepts '0' and '-1.5' outright, silently converting every amount to nothing or
// to its own negation. Each row is a rate that would have been taken.
it('refuses a rate moneyphp cannot read', function (mixed $rate): void {
    expect(fn (): ArrayExchange => new ArrayExchange(['USD' => ['SEK' => $rate]]))
        ->toThrow(InvalidConfiguration::class, 'USD/SEK');
})->with([
    'exponent notation, as PHP writes a small float' => [(string) 0.00001],
    'exponent notation, upper case'                  => ['1.0E5'],
    'exponent notation, lower case'                  => ['1e5'],
    'not a number'                                   => ['ten'],
    'empty'                                          => [''],
    'a number with a grouping separator'             => ['1,5'],
    'a leading plus'                                 => ['+1.5'],
    'no leading digit'                               => ['.5'],
    'not a number at all'                            => [null],
    'an array'                                       => [['1.5']],
    'not a number, as a float'                       => [NAN],
    'infinite'                                       => [INF],
    'negatively infinite'                            => [-INF],
]);

it('refuses a rate that is not more than zero', function (mixed $rate): void {
    expect(fn (): ArrayExchange => new ArrayExchange(['USD' => ['SEK' => $rate]]))
        ->toThrow(InvalidConfiguration::class, 'USD/SEK');
})->with([
    'zero as a string'     => ['0'],
    'zero with decimals'   => ['0.00'],
    'zero as an int'       => [0],
    'zero as a float'      => [0.0],
    'negative as a string' => ['-1.5'],
    'negative as an int'   => [-157],
    'negative as a float'  => [-10.8712],
    // Positive, and rendered at 14 decimals it is a zero rate — which converts every amount to
    // nothing, with nothing anywhere to say so.
    'too small to render' => [1.0e-20],
]);

it('says which of the two failures refused a rate', function (): void {
    expect(fn (): ArrayExchange => new ArrayExchange(['USD' => ['SEK' => '0']]))
        ->toThrow(InvalidConfiguration::class, 'is not more than zero')
        ->and(fn (): ArrayExchange => new ArrayExchange(['USD' => ['SEK' => 'ten']]))
        ->toThrow(InvalidConfiguration::class, 'is not a decimal number');
});

// A negative rate is refused for its sign rather than for its notation, so the message is about the
// sign — the failure it actually is.
it('refuses a negative rate for its sign', function (): void {
    expect(fn (): ArrayExchange => new ArrayExchange(['USD' => ['SEK' => -10.8712]]))
        ->toThrow(InvalidConfiguration::class, 'is not more than zero');
});

// foreach warns and carries on over a scalar, which would leave the table missing the currency it
// appeared to configure and the pair unresolvable for no stated reason.
it('refuses a rate that is not nested under a counter currency', function (): void {
    expect(fn (): ArrayExchange => new ArrayExchange(['USD' => '10.8712']))
        ->toThrow(InvalidConfiguration::class, 'gives "USD" a rate directly');
});

it('names the pair it refused', function (): void {
    expect(fn (): ArrayExchange => new ArrayExchange([
        'USD' => ['SEK' => '10.8712'],
        'EUR' => ['JPY' => '0'],
    ]))->toThrow(InvalidConfiguration::class, 'EUR/JPY');
});
