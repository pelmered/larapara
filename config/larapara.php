<?php

declare(strict_types=1);

use Pelmered\LaraPara\Currencies\Currency;
use Pelmered\LaraPara\Currencies\Providers\ISOCurrenciesProvider;
use Pelmered\LaraPara\Enum\RoundingMode;
use Pelmered\LaraPara\Exchange\ArrayExchange;

return [

    /*
    |---------------------------------------------------------------------------
    | Store format
    |---------------------------------------------------------------------------
    |
    | The format to store the value in the database.
    |
    */
    'store' => [
        'format' => 'int', // Allowed values: 'int' or 'decimal'

        // Decimals a decimal column keeps, which is what the column macros give it and what an
        // amount is refused for carrying more of. Most currencies needs only 2 so that might
        // be enough if you want to optimize. Three covers all ISO currencies except
        // CLF and UYW that needs 4
        // Crypto currencies needs up to 8
        'decimal_scale' => 3,
    ],
    /*
    |---------------------------------------------------------------------------
    | Default currency
    |---------------------------------------------------------------------------
    |
    | The currency ISO code to use if not set on the field.
    | For example: USD, EUR, SEK, etc.
    |
    */

    'default_currency' => env('MONEY_DEFAULT_CURRENCY', 'USD'),

    /*
    |---------------------------------------------------------------------------
    | International currency symbol
    |---------------------------------------------------------------------------
    |
    | Use international currency symbols. For example: USD, EUR, SEK instead of $, €, kr etc.
    |
    */
    'intl_currency_symbol' => env('MONEY_INTL_CURRENCY_SYMBOL', false),

    /*
    |---------------------------------------------------------------------------
    | Strict parsing
    |---------------------------------------------------------------------------
    |
    | MoneyFormatter::parseToMinor() forgives a separator that is out of place:
    | a dot is read as the decimal separator of the locale, and a grouping
    | separator out of position is dropped. Set this to true to accept only
    | what the locale itself writes, and throw for anything else.
    |
    | Every parseToMinor() call takes a `strict` argument that overrides this,
    | so a lenient form and a strict import can live in the same application.
    |
    */
    'parse' => [
        'strict' => env('MONEY_PARSE_STRICT', false),
    ],

    /*
    |---------------------------------------------------------------------------
    | Currency list
    |---------------------------------------------------------------------------
    |
    | Provide your own custom currency list provider.
    | It must implement the Pelmered\LaraPara\Currencies\Providers\CurrenciesProvider interface
    |
    */
    'currency_provider' => ISOCurrenciesProvider::class,

    /*
    |---------------------------------------------------------------------------
    | Available Currencies list
    |---------------------------------------------------------------------------
    |
    | Provide a list of available currencies for selection.
    | It should be a list of ISO 4217 currency codes.
    | For example: ['USD', 'EUR']
    | If you want to include all currencies, leave this as an empty array.
    | If you include all with an empty array, you may exclude currencies with 'excluded_currencies'.
    | 'excluded_currencies' does not have any effect when 'available_currencies' is set.
    | TIP: In your .env file, you can set MONEY_AVAILABLE_CURRENCIES as a comma-separated string like this:
    | MONEY_AVAILABLE_CURRENCIES="USD,EUR,SEK"
    |
    */
    'available_currencies' => env('MONEY_AVAILABLE_CURRENCIES', []),
    'excluded_currencies'  => [],

    /*
    |---------------------------------------------------------------------------
    | Currency column suffix
    |---------------------------------------------------------------------------
    |
    | Provide a suffix for the currency column.
    | For example: if the money amount is stored as 'amount', the currency column
    | would be 'amount_currency' with the default suffix.
    |
    */
    'currency_column_suffix' => env('MONEY_CURRENCY_COLUMN_SUFFIX', '_currency'),

    /*
    |---------------------------------------------------------------------------
    | Caching
    |---------------------------------------------------------------------------
    |
    | Set `type` to false to disable the currency cache.
    |
    */
    'currency_cache' => [
        'type' => env('MONEY_CURRENCY_CACHE', 'flexible'), // 'remember', 'flexible', 'forever', false
        'ttl'  => env('MONEY_CURRENCY_CACHE_TTL', [2592000, 31556926]), // 1 month, 1 year
    ],

    /*
    |---------------------------------------------------------------------------
    | Load crypto currencies
    |---------------------------------------------------------------------------
    |
    | Set to true to enable support for crypto currencies.
    |
    */
    'load_crypto_currencies' => env('MONEY_LOAD_CRYPTO_CURRENCIES', false),

    /*
    |---------------------------------------------------------------------------
    | Currency cast
    |---------------------------------------------------------------------------
    |
    | What currency object should Pelmered\LaraPara\Casts\CurrencyCast should cast to.
    | Supported values are:
    | - 'Pelmered\LaraPara\Currencies\Currency::class' (default and recommended)
    | - 'Money\Currency::class'
    |
    | This chooses the object a read hands back, not whether the code is validated: either way a
    | code 'available_currencies' does not list throws UnsupportedCurrency when the row is read.
    */
    'currency_cast_to' => env('MONEY_CURRENCY_CAST', Currency::class),

    /*
    |---------------------------------------------------------------------------
    | Currency conversion
    |---------------------------------------------------------------------------
    |
    | Pelmered\LaraPara\MoneyConverter\MoneyConverter converts an amount from one
    | currency into another through a `driver`: any implementation of
    | Money\Exchange, resolved from the container. The default one reads the
    | `rates` table below; moneyphp also ships drivers for florianv/swap and
    | florianv/exchanger, which answer one pair at a time over HTTP.
    |
    | `rates` is keyed base currency, then counter currency, and holds the rate
    | between the two currencies — 157 for USD/JPY, the number you would read off
    | a board, not one scaled by either currency's minor unit. Write a rate as a
    | string to keep every digit of it; a rate is read as a decimal at 14 places.
    |
    | `reverse` answers USD/SEK from a configured SEK/USD by dividing into 1.
    | `indirect` routes a pair the table omits through the currencies it has, and
    | is off by default: it asks the driver about every available currency, which
    | is free over a table and hundreds of HTTP requests over Swap.
    |
    | `rounding_mode` is how a converted amount is rounded to a whole minor unit,
    | and every call takes one that overrides it.
    |
    | Rates are cached per pair, and a pair the driver has no rate for is
    | remembered too, so a missing pair is not re-fetched on every request. The
    | cache is a flexible one: `ttl` is [fresh, stored] in seconds, an entry older
    | than `fresh` is served while it is refreshed after the response, and one
    | older than `stored` is fetched again inline. Set `enabled` to false to ask
    | the driver every time.
    |
    */
    'exchange' => [
        'driver'        => ArrayExchange::class,
        'rates'         => [],
        'reverse'       => env('MONEY_EXCHANGE_REVERSE', true),
        'indirect'      => env('MONEY_EXCHANGE_INDIRECT', false),
        'rounding_mode' => RoundingMode::HalfUp,
        'cache'         => [
            'enabled' => env('MONEY_EXCHANGE_CACHE', true),
            'store'   => env('MONEY_EXCHANGE_CACHE_STORE'),
            'ttl'     => [3600, 86400], // 1 hour fresh, 1 day stored
        ],
    ],
];
