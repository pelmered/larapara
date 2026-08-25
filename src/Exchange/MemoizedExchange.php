<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Exchange;

use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use PhpStaticAnalysis\Attributes\Throws;
use PhpStaticAnalysis\Attributes\Type;

/**
 * Asks the driver about a pair once, however many times it is asked.
 *
 * Sits directly around the driver, under every other layer and whether or not the rate cache is on,
 * because the driver is the expensive one: a table costs nothing to read twice, and a driver that
 * fetches one pair at a time over HTTP costs a request. One layer above, IndirectExchange's search
 * asks about the same pair more than once on its own — once while looking for a neighbour and again
 * while rebuilding the route it found — so this is not a hypothetical saving.
 *
 * A pair the driver has no rate for is remembered too. Without that, the search's every miss is
 * asked again, which over a driver that answers on demand is most of the requests it makes.
 */
class MemoizedExchange implements Exchange
{
    /**
     * The ratio of each pair asked about, or false where the driver had no rate for it.
     *
     * The ratio rather than the CurrencyPair: a pair carries the two Currency objects it was built
     * with, and moneyphp compares a currency by its code with a case-sensitive ===, so a pair built
     * for USD/SEK and handed back for a Money whose currency reads 'usd' would be refused by
     * Converter as a quote for some other currency.
     */
    #[Type('array<string, numeric-string|false>')]
    private array $ratios = [];

    public function __construct(private readonly Exchange $exchange) {}

    #[Throws(UnresolvableCurrencyPairException::class)]
    public function quote(MoneyCurrency $baseCurrency, MoneyCurrency $counterCurrency): CurrencyPair
    {
        $key = static::pairKey($baseCurrency, $counterCurrency);

        if (! array_key_exists($key, $this->ratios)) {
            try {
                $this->ratios[$key] = $this->exchange->quote($baseCurrency, $counterCurrency)->getConversionRatio();
            } catch (UnresolvableCurrencyPairException $unresolvableCurrencyPairException) {
                $this->ratios[$key] = false;

                throw $unresolvableCurrencyPairException;
            }
        }

        $ratio = $this->ratios[$key];

        if ($ratio === false) {
            throw UnresolvableCurrencyPairException::createFromCurrencies($baseCurrency, $counterCurrency);
        }

        return new CurrencyPair($baseCurrency, $counterCurrency, $ratio);
    }

    protected static function pairKey(MoneyCurrency $baseCurrency, MoneyCurrency $counterCurrency): string
    {
        return strtoupper($baseCurrency->getCode()).'/'.strtoupper($counterCurrency->getCode());
    }
}
