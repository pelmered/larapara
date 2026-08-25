<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Exchange;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use PhpStaticAnalysis\Attributes\Returns;
use PhpStaticAnalysis\Attributes\Throws;
use PhpStaticAnalysis\Attributes\Type;

/**
 * Keeps the rate of each pair in the cache, and keeps the absence of one too.
 *
 * A flexible cache, so a rate older than the fresh window is served while it is fetched again after
 * the response rather than making somebody wait for it, and one older than the stored window is
 * fetched inline. A rate that is an hour old is a rate; a request that blocks on an exchange feed is
 * a page that does not load.
 *
 * A pair the driver has no rate for is remembered as `false`, which is why this is worth having at
 * all under IndirectExchange: the search asks about every available currency it has not ruled out,
 * and almost all of those are misses. Remembered rather than re-asked, they are one probe each per
 * fresh window instead of one per request. A remembered miss is re-asked like anything else — the
 * refresh after the fresh window runs whether the entry is a rate or the absence of one — so a pair
 * the feed starts publishing is picked up without anything being cleared.
 */
class CachedExchange implements Exchange
{
    public const KEY_PREFIX = 'larapara:rate:';

    /**
     * Key the flexible cache keeps the age of an entry under.
     *
     * Illuminate\Cache\Repository writes this key itself and names it in a constant, but only from
     * Laravel 13; the two lines before that spell the same string inline, so the string is what works
     * across the range this package supports.
     */
    public const FLEXIBLE_CREATED_KEY_PREFIX = 'illuminate:cache:flexible:created:';

    /**
     * Seconds a rate is fresh for, and seconds it is kept at all, where nothing is configured.
     */
    public const DEFAULT_TTL = [3600, 86400];

    #[Type('array{0: int, 1: int}')]
    private readonly array $ttl;

    public function __construct(
        private readonly Exchange $exchange,
        private readonly ?string $store = null,
        mixed $ttl = null,
    ) {
        $this->ttl = static::flexibleTtl($ttl ?? self::DEFAULT_TTL);
    }

    #[Throws(UnresolvableCurrencyPairException::class)]
    public function quote(MoneyCurrency $baseCurrency, MoneyCurrency $counterCurrency): CurrencyPair
    {
        $ratio = $this->cache()->flexible(
            static::key($baseCurrency, $counterCurrency),
            $this->ttl,
            function () use ($baseCurrency, $counterCurrency): string|false {
                // The callback must not throw. Repository::flexible() runs it inline on a cold miss,
                // but on a stale hit it runs inside defer() — after the response has been sent, where
                // an exception has nowhere to go and takes the rest of the deferred queue with it. A
                // pair with no rate is what `false` records; it is thrown for below instead.
                try {
                    return $this->exchange->quote($baseCurrency, $counterCurrency)->getConversionRatio();
                } catch (UnresolvableCurrencyPairException) {
                    return false;
                }
            }
        );

        // Deliberately only that one exception: a misconfigured exchange is not a missing rate, and
        // caching it as one would hide it. It surfaces from the cold-miss path, which runs inline. A
        // configuration that breaks between writing an entry and refreshing it does throw inside
        // defer(), which is a state nothing can convert an amount in anyway.
        if ($ratio === false) {
            throw UnresolvableCurrencyPairException::createFromCurrencies($baseCurrency, $counterCurrency);
        }

        return new CurrencyPair($baseCurrency, $counterCurrency, $ratio);
    }

    /**
     * Drops a cached rate, so the next conversion asks the driver for it.
     *
     * There is nothing that clears every rate: they expire, and a stale one is refreshed on its own.
     * This is for the single pair somebody knows is wrong — a rate keyed in by hand, a feed that
     * published a bad figure — and it drops the companion key the flexible cache keeps the age of the
     * entry under along with the entry, since an age with no entry is read as a cold miss anyway.
     */
    public function forget(MoneyCurrency|\Stringable|string $baseCurrency, MoneyCurrency|\Stringable|string $counterCurrency): void
    {
        $key   = static::key($baseCurrency, $counterCurrency);
        $cache = $this->cache();

        $cache->forget($key);
        $cache->forget(self::FLEXIBLE_CREATED_KEY_PREFIX.$key);
    }

    /**
     * The key a pair's rate is kept under: `larapara:rate:USD/SEK`.
     *
     * Public because it is the only address of a cached rate: an application that wants to drop one
     * without holding this object can forget the key itself.
     */
    public static function key(MoneyCurrency|\Stringable|string $baseCurrency, MoneyCurrency|\Stringable|string $counterCurrency): string
    {
        return self::KEY_PREFIX
            .strtoupper(trim((string) $baseCurrency)).'/'
            .strtoupper(trim((string) $counterCurrency));
    }

    protected function cache(): Repository
    {
        return Cache::store($this->store);
    }

    /**
     * The TTL as the [fresh, stored] pair `flexible` takes, from either shape of the config value.
     *
     * The same coercion CurrencyRepository does for the currency list, for the same reason: a TTL can
     * be set from the environment, where everything is a string, and passing the wrong shape does not
     * fail loudly — a string TTL is read one character at a time and an array one becomes the int 1,
     * so a rate lives for seconds instead of an hour with nothing to show that it did.
     */
    #[Returns('array{0: int, 1: int}')]
    protected static function flexibleTtl(mixed $ttl): array
    {
        if (is_array($ttl)) {
            return [(int) ($ttl[0] ?? 0), (int) ($ttl[1] ?? $ttl[0] ?? 0)];
        }

        return [(int) $ttl, (int) $ttl];
    }
}
