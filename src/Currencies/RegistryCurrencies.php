<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Currencies;

use ArrayIterator;
use Money\Currencies;
use Money\Currency as MoneyCurrency;
use Money\Exception\UnknownCurrencyException;
use Pelmered\LaraPara\Exceptions\UnsupportedCurrency;
use Pelmered\LaraPara\MoneyFormatter\MoneyFormatter;
use PhpStaticAnalysis\Attributes\Returns;
use PhpStaticAnalysis\Attributes\Throws;
use PhpStaticAnalysis\Attributes\Type;
use Traversable;

/**
 * The configured currency registry, as the currency list moneyphp asks for scales.
 *
 * Money PHP takes a `Currencies` wherever it needs to know how many decimals a currency counts in —
 * `Converter` scales a conversion ratio by the difference between the two, and `IndirectExchange`
 * walks this list looking for a route. Its own `ISOCurrencies` answers two for BTC and refuses a
 * currency ISO has never heard of, so a conversion routed through it lands orders of magnitude out
 * for crypto and for any currency a custom provider rescaled. This answers from the registry, which
 * is where the scale of an amount comes from everywhere else in this package.
 */
class RegistryCurrencies implements Currencies
{
    /**
     * The registry as moneyphp currencies, and the collection they were built from.
     *
     * IndirectExchange iterates this list once per currency it considers, which is every configured
     * currency on a route it does not find — so building it per iteration is the difference between
     * one pass over the registry and a few hundred. Held against the collection object rather than
     * for the life of the instance: CurrencyRepository hands back the same one while its own memo
     * stands and a new one once the configuration behind it changed, so this follows it for free.
     */
    private ?CurrencyCollection $source = null;

    #[Type('list<MoneyCurrency>')]
    private array $currencies = [];

    public function contains(MoneyCurrency $currency): bool
    {
        return CurrencyRepository::isValidCode($currency->getCode());
    }

    /**
     * Deliberately stricter than MoneyFormatter::getMinorUnit(), which falls back to ISO and then to
     * two decimals so that ICU always has something to render: a currency outside this application's
     * list has no scale to be asked for, and answering two would convert an amount into a currency
     * it refuses to store. Strictness here is about membership; the scale itself still comes from the
     * formatter, so both sides of a conversion count in the decimals everything else counts in.
     */
    #[Throws(UnknownCurrencyException::class)]
    public function subunitFor(MoneyCurrency $currency): int
    {
        try {
            return MoneyFormatter::getMinorUnit(Currency::fromCode($currency->getCode()));
        } catch (UnsupportedCurrency $unsupportedCurrency) {
            throw new UnknownCurrencyException($unsupportedCurrency->getMessage(), $unsupportedCurrency->getCode(), previous: $unsupportedCurrency);
        }
    }

    #[Returns('Traversable<int, MoneyCurrency>')]
    public function getIterator(): Traversable
    {
        $currencies = CurrencyRepository::getAvailableCurrencies();

        if ($this->source !== $currencies) {
            $this->source     = $currencies;
            $this->currencies = array_values(array_map(
                static fn (Currency $currency): MoneyCurrency => $currency->toMoneyCurrency(),
                $currencies->all(),
            ));
        }

        return new ArrayIterator($this->currencies);
    }
}
