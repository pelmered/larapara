<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Tests\Support\Exchange;

use Money\Currency as MoneyCurrency;
use Money\CurrencyPair;
use Money\Exception\UnresolvableCurrencyPairException;
use Money\Exchange;
use PhpStaticAnalysis\Attributes\Param;
use PhpStaticAnalysis\Attributes\Type;

/**
 * An exchange over a table of rates that counts what it was asked.
 *
 * The contract this package extends through is Money\Exchange, so a test binds one of these rather
 * than a Swap or an Exchanger: neither is a dependency of this package, and neither can be asked for
 * a table of rates anyway — they answer one pair at a time over HTTP, which is the whole reason the
 * extension point is quote() and not a list of rates.
 */
class SpyExchange implements Exchange
{
    /**
     * Every pair asked about, in order, as "USD/SEK".
     */
    #[Type('list<string>')]
    public array $asked = [];

    #[Param(rates: 'array<string, array<string, numeric-string>>')]
    public function __construct(
        #[Type('array<string, array<string, numeric-string>>')]
        private readonly array $rates = []
    ) {}

    public function quote(MoneyCurrency $baseCurrency, MoneyCurrency $counterCurrency): CurrencyPair
    {
        $this->asked[] = $baseCurrency->getCode().'/'.$counterCurrency->getCode();

        $ratio = $this->rates[$baseCurrency->getCode()][$counterCurrency->getCode()] ?? null;

        if ($ratio === null) {
            throw UnresolvableCurrencyPairException::createFromCurrencies($baseCurrency, $counterCurrency);
        }

        return new CurrencyPair($baseCurrency, $counterCurrency, $ratio);
    }

    /**
     * How many times a pair was asked about, in either direction.
     */
    public function timesAsked(?string $pair = null): int
    {
        if ($pair === null) {
            return count($this->asked);
        }

        return count(array_filter($this->asked, static fn (string $asked): bool => $asked === $pair));
    }
}
