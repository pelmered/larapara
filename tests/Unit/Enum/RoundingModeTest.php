<?php

declare(strict_types=1);

use Money\Money;
use Pelmered\LaraPara\Enum\RoundingMode;

it('has a case for every rounding mode moneyphp has', function (): void {
    expect(RoundingMode::cases())->toHaveCount(8);
});

it('maps every case to the moneyphp constant it names', function (RoundingMode $roundingMode, int $expected): void {
    expect($roundingMode->toMoney())->toBe($expected);
})->with([
    'half up'                => [RoundingMode::HalfUp, Money::ROUND_HALF_UP],
    'half down'              => [RoundingMode::HalfDown, Money::ROUND_HALF_DOWN],
    'half even'              => [RoundingMode::HalfEven, Money::ROUND_HALF_EVEN],
    'half odd'               => [RoundingMode::HalfOdd, Money::ROUND_HALF_ODD],
    'up'                     => [RoundingMode::Up, Money::ROUND_UP],
    'down'                   => [RoundingMode::Down, Money::ROUND_DOWN],
    'half positive infinity' => [RoundingMode::HalfPositiveInfinity, Money::ROUND_HALF_POSITIVE_INFINITY],
    'half negative infinity' => [RoundingMode::HalfNegativeInfinity, Money::ROUND_HALF_NEGATIVE_INFINITY],
]);

// Backed by strings rather than by moneyphp's integers so a mode survives being written in
// configuration and cached with it, and so EnumHelpers — which reads the values as strings — works.
it('is backed by names rather than by the numbers moneyphp uses', function (): void {
    expect(RoundingMode::values())->toBe([
        'half_up',
        'half_down',
        'half_even',
        'half_odd',
        'up',
        'down',
        'half_positive_infinity',
        'half_negative_infinity',
    ])->and(RoundingMode::array())->toHaveKey('half_up', 'HalfUp')
        ->and(RoundingMode::from('half_even'))->toBe(RoundingMode::HalfEven);
});
