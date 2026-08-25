<?php

declare(strict_types=1);

use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Money\Currency as MoneyCurrency;
use Pelmered\LaraPara\Currencies\CurrencyRepository;
use Pelmered\LaraPara\Exceptions\ExchangeRateNotFound;
use Pelmered\LaraPara\Exchange\CachedExchange;
use Pelmered\LaraPara\MoneyConverter\MoneyConverter;
use Pelmered\LaraPara\Tests\Support\Exchange\SpyExchange;

beforeEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();

    Config::set('larapara.available_currencies', ['USD', 'EUR', 'SEK']);
    Config::set('larapara.exchange.cache.enabled', true);
    Config::set('larapara.exchange.cache.ttl', [3600, 86400]);
    Config::set('larapara.exchange.driver', SpyExchange::class);
});

afterEach(function (): void {
    CurrencyRepository::clearCache();
    MoneyConverter::clearMemo();
});

/**
 * Binds a driver that counts what it was asked, and answers only the pairs given to it.
 */
function spyDriver(array $rates = []): SpyExchange
{
    $spy = new SpyExchange($rates);

    app()->instance(SpyExchange::class, $spy);

    return $spy;
}

it('asks the driver for a rate once', function (): void {
    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712')
        ->and(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712')
        ->and($spy->timesAsked('USD/SEK'))->toBe(1);
});

// The reason this is worth having under the route search, which asks about every available currency
// it has not ruled out and misses on almost all of them. Remembered, those are one probe each per
// fresh window rather than one per request.
it('remembers that the driver had no rate for a pair', function (): void {
    $spy = spyDriver();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class)
        ->and(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    // Twice, not four times: reversal asks the other direction as well, and both are remembered.
    expect($spy->timesAsked())->toBe(2)
        ->and($spy->asked)->toBe(['USD/SEK', 'SEK/USD']);
});

it('writes both of the keys a flexible cache keeps', function (): void {
    spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');

    // The framework's own key, spelled out rather than read from it: it is a constant only from
    // Laravel 13, and if the string ever changes this test is where it should be noticed.
    $key        = 'larapara:rate:USD/SEK';
    $createdKey = 'illuminate:cache:flexible:created:'.$key;

    expect(CachedExchange::key('usd', ' sek '))->toBe($key)
        ->and(Cache::get($key))->toBe('10.8712')
        ->and(Cache::has($createdKey))->toBeTrue();
});

// A miss is kept as false rather than as an absence, since only null reads as absent — that is what
// makes remembering one possible at all. Never a serialized CurrencyPair: a pair carries the two
// Currency objects it was built with, and moneyphp compares a currency by its code with a
// case-sensitive ===, so a pair read back for a Money whose currency reads 'usd' would be refused.
it('keeps the ratio, and keeps a miss as false', function (): void {
    spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');

    expect(Cache::get('larapara:rate:USD/SEK'))->toBe('10.8712')
        ->and(Cache::get('larapara:rate:SEK/USD'))->toBeNull();

    // SEK/USD is only asked for, and missed, when the pair is asked for that way round.
    expect(fn (): string => MoneyConverter::rate('EUR', 'SEK'))->toThrow(ExchangeRateNotFound::class)
        ->and(Cache::get('larapara:rate:EUR/SEK'))->toBeFalse();
});

it('serves a rate while it is refreshed, and refreshes it after the response', function (): void {
    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712');

    // The rate moves while the cached one is still fresh, so nothing notices yet.
    $spy = spyDriver(['USD' => ['SEK' => '11.4520']]);
    MoneyConverter::clearMemo();

    $this->travel(30)->minutes();

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712')
        ->and($spy->timesAsked())->toBe(0);

    // Past the fresh window: the stale rate is served, and the refresh is deferred until after the
    // response rather than made to wait for the driver.
    $this->travel(31)->minutes();

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712')
        ->and($spy->timesAsked())->toBe(0);

    app(DeferredCallbackCollection::class)->invoke();

    expect($spy->timesAsked('USD/SEK'))->toBe(1)
        ->and(MoneyConverter::rate('USD', 'SEK'))->toBe('11.4520');
});

it('asks the driver inline once a rate is past the stored window', function (): void {
    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');

    $spy = spyDriver(['USD' => ['SEK' => '11.4520']]);
    MoneyConverter::clearMemo();

    $this->travel(2)->days();

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('11.4520')
        ->and($spy->timesAsked('USD/SEK'))->toBe(1);
});

// Repository::flexible() runs the callback inside defer() on a stale hit, after the response has been
// sent, where an exception has nowhere to go and takes the rest of the deferred queue with it. So a
// pair with no rate is recorded rather than thrown for, and the exception is raised out here.
it('never throws from inside the deferred refresh', function (): void {
    spyDriver();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    $this->travel(61)->minutes();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    // Would raise the UnresolvableCurrencyPairException out of the deferred queue if the callback
    // let it escape.
    app(DeferredCallbackCollection::class)->invoke();

    expect(Cache::get('larapara:rate:USD/SEK'))->toBeFalse();
});

// A remembered miss is refreshed like anything else, so a pair the feed starts publishing is picked
// up without anything being cleared.
it('picks up a pair the driver starts answering', function (): void {
    spyDriver();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    spyDriver(['USD' => ['SEK' => '10.8712']]);
    MoneyConverter::clearMemo();

    $this->travel(61)->minutes();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    app(DeferredCallbackCollection::class)->invoke();

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712');
});

// Reversal sits outside the cache, so what a reversed lookup leaves behind looks alarming and is right:
// the forward pair is cached as a miss, because the driver genuinely has no rate for it, and the reverse
// is cached as the rate the driver gave. The division is redone per request; the driver, which is the
// expensive part, is asked once per pair per fresh window either way.
it('caches the direction the driver answered, and the miss it did not', function (): void {
    $spy = spyDriver(['SEK' => ['USD' => '0.092']]);

    MoneyConverter::rate('USD', 'SEK');
    MoneyConverter::clearMemo();
    MoneyConverter::rate('USD', 'SEK');

    expect($spy->asked)->toBe(['USD/SEK', 'SEK/USD'])
        ->and(Cache::get('larapara:rate:USD/SEK'))->toBeFalse()
        ->and(Cache::get('larapara:rate:SEK/USD'))->toBe('0.092');
});

it('drops both keys of a rate it is told to forget', function (): void {
    $exchange = new CachedExchange(new SpyExchange(['USD' => ['SEK' => '10.8712']]));

    $exchange->quote(new MoneyCurrency('USD'), new MoneyCurrency('SEK'));

    $key        = CachedExchange::key('USD', 'SEK');
    $createdKey = 'illuminate:cache:flexible:created:'.$key;

    expect(Cache::has($key))->toBeTrue()
        ->and(Cache::has($createdKey))->toBeTrue();

    $exchange->forget('usd', 'sek');

    expect(Cache::has($key))->toBeFalse()
        ->and(Cache::has($createdKey))->toBeFalse();
});

// The same coercion the currency cache does, for the same reason: a TTL set from the environment is a
// string, and passing the wrong shape does not fail loudly — a string TTL is read one character at a
// time, so a rate would live for seconds instead of an hour with nothing to show that it did.
it('keeps a cached rate for the configured time', function (mixed $ttl): void {
    Config::set('larapara.exchange.cache.ttl', $ttl);

    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');

    $this->travel(30)->seconds();

    expect(MoneyConverter::rate('USD', 'SEK'))->toBe('10.8712')
        ->and($spy->timesAsked())->toBe(1);
})->with([
    'the config pair'  => [[3600, 86400]],
    'seconds'          => [3600],
    'seconds as text'  => ['3600'],
    'a one-item array' => [[3600]],
]);

it('uses the cache store it is pointed at', function (): void {
    Config::set('cache.stores.rates', ['driver' => 'array']);
    Config::set('larapara.exchange.cache.store', 'rates');

    spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');

    expect(Cache::store('rates')->has('larapara:rate:USD/SEK'))->toBeTrue()
        ->and(Cache::store('array')->has('larapara:rate:USD/SEK'))->toBeFalse();
});

it('asks the driver every time when the cache is off', function (): void {
    Config::set('larapara.exchange.cache.enabled', false);

    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');
    MoneyConverter::clearMemo();
    MoneyConverter::rate('USD', 'SEK');

    expect($spy->timesAsked('USD/SEK'))->toBe(2)
        ->and(Cache::has('larapara:rate:USD/SEK'))->toBeFalse();
});

// Unconditional, under the rate cache and under everything else: the driver is the expensive one, so
// it is asked once per pair per request whether or not rates are cached across them.
it('asks the driver once per pair even with the cache off', function (): void {
    Config::set('larapara.exchange.cache.enabled', false);

    $spy = spyDriver(['USD' => ['SEK' => '10.8712']]);

    MoneyConverter::rate('USD', 'SEK');
    MoneyConverter::rate('USD', 'SEK');

    expect($spy->timesAsked('USD/SEK'))->toBe(1);
});

it('remembers a miss for the request even with the cache off', function (): void {
    Config::set('larapara.exchange.cache.enabled', false);

    $spy = spyDriver();

    expect(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class)
        ->and(fn (): string => MoneyConverter::rate('USD', 'SEK'))->toThrow(ExchangeRateNotFound::class);

    expect($spy->asked)->toBe(['USD/SEK', 'SEK/USD']);
});
