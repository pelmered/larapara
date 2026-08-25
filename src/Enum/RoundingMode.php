<?php

declare(strict_types=1);

namespace Pelmered\LaraPara\Enum;

use Money\Money;
use Pelmered\LaraPara\Concerns\EnumHelpers;
use PhpStaticAnalysis\Attributes\Returns;

/**
 * How a converted amount is rounded to a whole minor unit of the currency it lands in.
 *
 * The cases are moneyphp's own rounding modes, which it names as integer constants on Money. Backed
 * by strings rather than by those integers, so that a mode survives being written in configuration,
 * cached with it, or chosen in a request — and because a mode is a name to configure rather than a
 * number to compute with, which is also what EnumHelpers reads the values as.
 */
enum RoundingMode: string
{
    use EnumHelpers;

    case HalfUp = 'half_up';

    case HalfDown = 'half_down';

    case HalfEven = 'half_even';

    case HalfOdd = 'half_odd';

    case Up = 'up';

    case Down = 'down';

    case HalfPositiveInfinity = 'half_positive_infinity';

    case HalfNegativeInfinity = 'half_negative_infinity';

    #[Returns('Money::ROUND_*')]
    public function toMoney(): int
    {
        return match ($this) {
            self::HalfUp               => Money::ROUND_HALF_UP,
            self::HalfDown             => Money::ROUND_HALF_DOWN,
            self::HalfEven             => Money::ROUND_HALF_EVEN,
            self::HalfOdd              => Money::ROUND_HALF_ODD,
            self::Up                   => Money::ROUND_UP,
            self::Down                 => Money::ROUND_DOWN,
            self::HalfPositiveInfinity => Money::ROUND_HALF_POSITIVE_INFINITY,
            self::HalfNegativeInfinity => Money::ROUND_HALF_NEGATIVE_INFINITY,
        };
    }
}
