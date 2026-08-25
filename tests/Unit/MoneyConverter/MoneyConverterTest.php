<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Money\Currency as MoneyCurrency;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Money;
use Pelmered\LaraPara\Currencies\Currency;
use Pelmered\LaraPara\Currencies\CurrencyRepository;
use Pelmered\LaraPara\Enum\RoundingMode;
use Pelmered\LaraPara\Exceptions\ExchangeRateNotFound;
use Pelmered\LaraPara\Exceptions\InvalidAmount;
use Pelmered\LaraPara\Exceptions\InvalidConfiguration;
use Pelmered\LaraPara\Exceptions\UnsupportedCurrency;
use Pelmered\LaraPara\MoneyConverter\MoneyConverter;
use Pelmered\LaraPara\Tests\Support\Exchange\SpyExchange;

beforeEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();

    Config::set('larapara.available_currencies', ['USD', 'EUR', 'SEK', 'JPY', 'BHD']);
    Config::set('larapara.exchange.rates', [
        'USD' => ['SEK' => '10.8712', 'JPY' => '157', 'BHD' => '0.376'],
        'JPY' => ['USD' => '0.0064'],
        'BHD' => ['JPY' => '416'],
    ]);
});

afterEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();
});

// The numbers that fail against moneyphp's own ISOCurrencies, or against any bridge that assumes two
// decimals. A rate is scaled by the difference in minor units between the two currencies, so the
// amount that comes back is whole minor units of the currency it landed in.
it('converts an amount into whole minor units of the currency it lands in', function (
    int $amount,
    string $from,
    string $to,
    string $expected,
): void {
    $converted = MoneyConverter::convertMinor($amount, $from, $to);

    expect($converted->getAmount())->toBe($expected)
        ->and($converted->getCurrency()->getCode())->toBe($to);
})->with([
    // $100.00 at ¥157 to the dollar is ¥15700, and JPY counts no decimals at all.
    'two decimals to none' => [10000, 'USD', 'JPY', '15700'],
    // $100.00 at 0.376 BHD to the dollar is 37.600 BHD, and BHD counts three.
    'two decimals to three' => [10000, 'USD', 'BHD', '37600'],
    // ¥15700 at $0.0064 to the yen is $100.48.
    'none to two decimals' => [15700, 'JPY', 'USD', '10048'],
    // 37.600 BHD at ¥416 to the dinar is ¥15641.6, rounded half up.
    'three decimals to none' => [37600, 'BHD', 'JPY', '15642'],
]);

// The scaling on its own, with the rate taken out of it: a rate of exactly 1 still moves the decimal
// point, because the two currencies count in different numbers of decimals.
it('scales by the difference in minor units even at a rate of one', function (): void {
    Config::set('larapara.exchange.rates', ['USD' => ['JPY' => '1']]);

    expect(MoneyConverter::convertMinor(10000, 'USD', 'JPY')->getAmount())->toBe('100');
});

it('converts into a crypto currency, which ISO 4217 has no scale for', function (): void {
    Config::set('larapara.load_crypto_currencies', true);
    Config::set('larapara.available_currencies', ['USD', 'BTC']);
    Config::set('larapara.exchange.rates', ['USD' => ['BTC' => '0.000015']]);

    // $100.00 at 0.000015 BTC to the dollar is 0.0015 BTC, which is 150000 of BTC's eight decimals.
    $converted = MoneyConverter::convertMinor(10000, 'USD', 'BTC');

    expect($converted->getAmount())->toBe('150000')
        ->and($converted->getCurrency()->getCode())->toBe('BTC');
});

it('converts a Money object', function (): void {
    $converted = MoneyConverter::convert(new Money(10000, new MoneyCurrency('USD')), 'JPY');

    expect($converted->getAmount())->toBe('15700')
        ->and($converted->getCurrency()->getCode())->toBe('JPY');
});

it('takes a currency in any shape either end accepts', function (mixed $to): void {
    expect(MoneyConverter::convert(new Money(10000, new MoneyCurrency('USD')), $to)->getAmount())
        ->toBe('15700');
})->with([
    'a code'            => ['JPY'],
    'a lower case code' => ['jpy'],
    'a padded code'     => [' JPY '],
    'a Currency'        => [fn (): Currency => Currency::fromCode('JPY')],
    'a Money currency'  => [fn (): MoneyCurrency => new MoneyCurrency('JPY')],
]);

// The rate a person would read off a board, between the two currencies themselves — not the number
// convert() multiplies an amount by, which is this one scaled by the difference in minor units
// (1.57 for USD/JPY) and is a ratio between two counts of minor units.
it('answers the rate the exchange publishes rather than the scaled one', function (): void {
    expect(MoneyConverter::rate('USD', 'JPY'))->toBe('157')
        ->and(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712');
});

it('reads an amount in minor units the way every other amount is read', function (): void {
    expect(MoneyConverter::convertMinor('10000', 'USD', 'JPY')->getAmount())->toBe('15700')
        ->and(fn (): Money => MoneyConverter::convertMinor('100.00', 'USD', 'JPY'))
        ->toThrow(InvalidAmount::class);
});

it('rounds a converted amount the way it is asked to', function (RoundingMode $roundingMode, string $expected): void {
    // 37.600 BHD at ¥416 to the dinar is ¥15641.6, which no whole yen is.
    expect(MoneyConverter::convertMinor(37600, 'BHD', 'JPY', $roundingMode)->getAmount())->toBe($expected);
})->with([
    'up'        => [RoundingMode::Up, '15642'],
    'down'      => [RoundingMode::Down, '15641'],
    'half up'   => [RoundingMode::HalfUp, '15642'],
    'half down' => [RoundingMode::HalfDown, '15642'],
]);

it('rounds with the configured mode when a call names none', function (): void {
    Config::set('larapara.exchange.rounding_mode', RoundingMode::Down);

    expect(MoneyConverter::convertMinor(37600, 'BHD', 'JPY')->getAmount())->toBe('15641');
});

// Enum cases survive `config:cache`, but a mode set from an environment file is the string a case is
// backed by, so both are accepted.
it('takes a configured rounding mode as an enum case or as its value', function (): void {
    Config::set('larapara.exchange.rounding_mode', 'down');

    expect(MoneyConverter::convertMinor(37600, 'BHD', 'JPY')->getAmount())->toBe('15641');
});

it('refuses a currency this application does not support', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'SEK']);

    expect(fn (): Money => MoneyConverter::convertMinor(10000, 'USD', 'JPY'))
        ->toThrow(UnsupportedCurrency::class)
        ->and(fn (): Money => MoneyConverter::convertMinor(10000, 'JPY', 'USD'))
        ->toThrow(UnsupportedCurrency::class)
        ->and(fn (): string => MoneyConverter::rate('USD', 'JPY'))
        ->toThrow(UnsupportedCurrency::class);
});

// Before the short circuit, not after: converting a currency to itself is still a conversion between
// two currencies this application has to support, so USD to USD with USD left out of
// `available_currencies` is a mistake rather than a no-op.
it('refuses an unsupported currency even converting it to itself', function (): void {
    Config::set('larapara.available_currencies', ['SEK']);

    expect(fn (): Money => MoneyConverter::convertMinor(10000, 'USD', 'USD'))
        ->toThrow(UnsupportedCurrency::class)
        ->and(fn (): string => MoneyConverter::rate('USD', 'USD'))
        ->toThrow(UnsupportedCurrency::class);
});

it('converts a currency to itself without asking the exchange', function (): void {
    $spy = new SpyExchange;
    Config::set('larapara.exchange.driver', SpyExchange::class);
    app()->instance(SpyExchange::class, $spy);

    $money = new Money(10000, new MoneyCurrency('USD'));

    expect(MoneyConverter::convert($money, 'USD'))->toBe($money)
        ->and(MoneyConverter::convertMinor(10000, 'USD', 'usd')->getAmount())->toBe('10000')
        ->and(MoneyConverter::rate('USD', 'USD'))->toBe('1')
        ->and($spy->asked)->toBe([]);
});

// moneyphp compares a currency by its code with a case-sensitive ===, and Converter refuses a quote
// whose base currency is not equal to the money's own. So a Money built with a lower-cased code is the
// path every layer has to leave the caller's own currency objects alone on: it is why the two caching
// layers keep the ratio and rebuild the pair around the currencies they were passed, rather than
// keeping the CurrencyPair the driver returned.
it('converts a Money whose currency code is not upper case', function (): void {
    $converted = MoneyConverter::convert(new Money(10000, new MoneyCurrency('usd')), 'SEK');

    expect($converted->getAmount())->toBe('108712')
        ->and($converted->getCurrency()->getCode())->toBe('SEK');
});

it('converts a lower cased currency through every layer', function (): void {
    Config::set('larapara.exchange.cache.enabled', true);

    // Cached, then memoized, then read back for the same pair spelled the other way.
    expect(MoneyConverter::convert(new Money(10000, new MoneyCurrency('usd')), 'SEK')->getAmount())
        ->toBe('108712')
        ->and(MoneyConverter::convert(new Money(10000, new MoneyCurrency('USD')), 'sek')->getAmount())
        ->toBe('108712');

    // And through reversal, which builds a pair of its own from the currencies it was handed.
    expect(MoneyConverter::convert(new Money(10000, new MoneyCurrency('sek')), 'usd')->getAmount())
        ->toBe('920');
});

// A refund is an amount like any other, and a Money holds a negative one.
it('converts a negative amount, and zero', function (): void {
    expect(MoneyConverter::convertMinor(-10000, 'USD', 'JPY')->getAmount())->toBe('-15700')
        ->and(MoneyConverter::convertMinor(0, 'USD', 'JPY')->getAmount())->toBe('0')
        ->and(MoneyConverter::convertMinor(-10000, 'USD', 'USD')->getAmount())->toBe('-10000');
});

// The converted amount is whole minor units of the currency it landed in, which is exactly what the
// cast writes — so what comes out of a conversion goes into a money column without anything in between.
it('stores a converted amount in a money column', function (): void {
    Schema::create('converted_posts', function (Blueprint $table): void {
        $table->id();
        $table->money('price');
        $table->timestamps();
    });

    $id = DB::table('converted_posts')->insertGetId([
        'price'          => MoneyConverter::convertMinor(10000, 'USD', 'JPY')->getAmount(),
        'price_currency' => 'JPY',
        'created_at'     => now(),
        'updated_at'     => now(),
    ]);

    $row = DB::table('converted_posts')->find($id);

    expect($row->price)->toEqual(15700)
        ->and($row->price_currency)->toBe('JPY');
});

// A mode the enum has no case for. The ValueError names the value and the enum but not the config key
// it was read from, which is the one misconfiguration in this feature that does not say where to look.
it('refuses a configured rounding mode that is not a case', function (): void {
    Config::set('larapara.exchange.rounding_mode', 'sideways');

    expect(fn (): Money => MoneyConverter::convertMinor(10000, 'USD', 'JPY'))
        ->toThrow(ValueError::class, 'is not a valid backing value for enum');
});

it('says which pair has no rate', function (): void {
    expect(fn (): Money => MoneyConverter::convertMinor(10000, 'USD', 'EUR'))
        ->toThrow(ExchangeRateNotFound::class, 'No exchange rate from USD to EUR')
        ->and(fn (): string => MoneyConverter::rate('USD', 'EUR'))
        ->toThrow(ExchangeRateNotFound::class, 'No exchange rate from USD to EUR');
});

// Chained, so which of the composed layers gave up is still readable.
it('carries the moneyphp exception a missing rate came from', function (): void {
    try {
        MoneyConverter::convertMinor(10000, 'USD', 'EUR');
    } catch (ExchangeRateNotFound $exchangeRateNotFound) {
        expect($exchangeRateNotFound->getPrevious())
            ->toBeInstanceOf(UnresolvableCurrencyPairException::class);

        return;
    }

    $this->fail('Expected an ExchangeRateNotFound.');
});

// A table nobody filled in is a different thing from a pair nobody publishes, and it stays a
// different thing: it is not wrapped as a missing rate, because adding that one pair would not fix it.
it('does not report an unconfigured exchange as a missing rate', function (): void {
    Config::set('larapara.exchange.rates', []);

    expect(fn (): Money => MoneyConverter::convertMinor(10000, 'USD', 'JPY'))
        ->toThrow(InvalidConfiguration::class, 'No exchange rates are configured')
        ->and(fn (): string => MoneyConverter::rate('USD', 'JPY'))
        ->toThrow(InvalidConfiguration::class, 'No exchange rates are configured');
});

it('refuses a driver that is not an exchange', function (): void {
    Config::set('larapara.exchange.driver', CurrencyRepository::class);

    expect(fn (): string => MoneyConverter::rate('USD', 'JPY'))
        ->toThrow(InvalidConfiguration::class, 'is not an implementation of Money\Exchange');
});

it('asks the configured driver for the rate', function (): void {
    $spy = new SpyExchange(['USD' => ['JPY' => '157']]);
    Config::set('larapara.exchange.driver', SpyExchange::class);
    app()->instance(SpyExchange::class, $spy);

    expect(MoneyConverter::convertMinor(10000, 'USD', 'JPY')->getAmount())->toBe('15700')
        ->and($spy->asked)->toBe(['USD/JPY']);
});
