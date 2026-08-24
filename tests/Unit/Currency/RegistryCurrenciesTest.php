<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Money\Currencies\ISOCurrencies;
use Money\Currency as MoneyCurrency;
use Money\Exception\UnknownCurrencyException;
use Pelmered\LaraPara\Currencies\CurrencyRepository;
use Pelmered\LaraPara\Currencies\Providers\CurrenciesProvider;
use Pelmered\LaraPara\Currencies\RegistryCurrencies;
use Pelmered\LaraPara\Exceptions\UnsupportedCurrency;
use Pelmered\LaraPara\Tests\TestCase;

/**
 * A provider that gives an ISO currency a scale ISO 4217 does not give it, which is one of the two
 * cases an ISO-backed conversion gets wrong. The other is a currency ISO has never heard of.
 */
class RescaledDollarProvider implements CurrenciesProvider
{
    public function loadCurrencies(): array
    {
        return [
            'USD' => [
                'alphabeticCode' => 'USD',
                'currency'       => 'US Dollar',
                'minorUnit'      => 4,
                'numericCode'    => 840,
            ],
        ];
    }
}

beforeEach(function (): void {
    CurrencyRepository::clearCache();
});

afterEach(function (): void {
    CurrencyRepository::clearCache();
});

it('answers a currency scale from the registry', function (string $code, int $subunit): void {
    Config::set('larapara.available_currencies', ['USD', 'JPY', 'BHD', 'CLF']);

    expect((new RegistryCurrencies)->subunitFor(new MoneyCurrency($code)))->toBe($subunit);
})->with([
    'two decimals'   => ['USD', 2],
    'no decimals'    => ['JPY', 0],
    'three decimals' => ['BHD', 3],
    'four decimals'  => ['CLF', 4],
]);

// The reason this class exists. ISOCurrencies has never heard of BTC, so a rate scaled through it
// either throws or — behind a fallback — counts 8 decimals as 2, which is six orders of magnitude of
// somebody's money.
it('answers a scale ISO has no answer for', function (): void {
    Config::set('larapara.load_crypto_currencies', true);
    Config::set('larapara.available_currencies', ['USD', 'BTC']);

    expect((new RegistryCurrencies)->subunitFor(new MoneyCurrency('BTC')))->toBe(8)
        ->and(fn (): int => (new ISOCurrencies)->subunitFor(new MoneyCurrency('BTC')))
        ->toThrow(UnknownCurrencyException::class);
});

// A provider is free to rescale a currency ISO also has, and the registry is what the rest of the
// package measures that currency in. ISO ahead of the registry is how an amount counted in four
// decimals came to be converted in two.
it('prefers the registry scale over the ISO one', function (): void {
    Config::set('larapara.currency_provider', RescaledDollarProvider::class);
    Config::set('larapara.available_currencies', ['USD']);

    expect((new RegistryCurrencies)->subunitFor(new MoneyCurrency('USD')))->toBe(4)
        ->and((new ISOCurrencies)->subunitFor(new MoneyCurrency('USD')))->toBe(2);
});

// Deliberately stricter than MoneyFormatter::getMinorUnit(), which answers two for a currency
// nothing has a scale for so that ICU always has something to render. A currency this application
// does not list has no scale to be asked for: converting into it would produce an amount it refuses
// to store.
it('refuses a currency this application does not list', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'EUR']);

    expect(fn (): int => (new RegistryCurrencies)->subunitFor(new MoneyCurrency('JPY')))
        ->toThrow(UnknownCurrencyException::class);
});

// Chained rather than replaced: moneyphp catches its own exception type, and the reason the currency
// was refused — which configuration list left it out — is only in the original.
it('carries the reason a currency was refused', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'EUR']);

    try {
        (new RegistryCurrencies)->subunitFor(new MoneyCurrency('JPY'));
    } catch (UnknownCurrencyException $unknownCurrencyException) {
        expect($unknownCurrencyException->getPrevious())->toBeInstanceOf(UnsupportedCurrency::class)
            ->and($unknownCurrencyException->getMessage())->toContain('JPY');

        return;
    }

    $this->fail('Expected an UnknownCurrencyException.');
});

it('contains exactly the configured currencies', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'SEK']);

    $currencies = new RegistryCurrencies;

    expect($currencies->contains(new MoneyCurrency('USD')))->toBeTrue()
        ->and($currencies->contains(new MoneyCurrency('sek')))->toBeTrue()
        ->and($currencies->contains(new MoneyCurrency('JPY')))->toBeFalse()
        ->and($currencies->contains(new MoneyCurrency('NOPE')))->toBeFalse();
});

it('iterates the configured currencies as moneyphp ones', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'JPY']);

    $currencies = iterator_to_array((new RegistryCurrencies)->getIterator());

    expect($currencies)->toHaveCount(2)
        ->and($currencies[0])->toBeInstanceOf(MoneyCurrency::class)
        ->and(array_map(static fn (MoneyCurrency $currency): string => $currency->getCode(), $currencies))
        ->toBe(['USD', 'JPY']);
});

// IndirectExchange iterates the whole list once per currency it considers, so this is the difference
// between one pass over the registry and a few hundred.
it('builds the iterated list once', function (): void {
    $currencies = new RegistryCurrencies;

    $currencies->getIterator();

    $first = TestCase::getProperty($currencies, 'currencies');

    $currencies->getIterator();

    // Identical arrays of identical objects: a rebuild would put new Money\Currency objects in them.
    expect(TestCase::getProperty($currencies, 'currencies'))->toBe($first);
});

it('rebuilds the iterated list when the configuration changes', function (): void {
    Config::set('larapara.available_currencies', ['USD', 'JPY']);

    $currencies = new RegistryCurrencies;

    expect(iterator_to_array($currencies->getIterator()))->toHaveCount(2);

    Config::set('larapara.available_currencies', ['USD', 'JPY', 'SEK']);

    expect(iterator_to_array($currencies->getIterator()))->toHaveCount(3);
});
