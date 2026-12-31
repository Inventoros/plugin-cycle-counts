<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Services;

/**
 * The tolerance rule, kept pure so it can be tested on its own.
 *
 *   variance = counted - expected
 *   percent  = |variance| / expected x 100, rounded to 2 places
 *              (null, meaning "infinitely far", when expected is 0 and the
 *              count is not)
 *   value    = |variance| x unit cost (core's adjustment value), or null
 *              when the product has no cost
 *
 * A count is outside the tolerance when it differs at all AND either the
 * percent is above the percent tolerance (strictly), or a value tolerance is
 * set and the value is above it (strictly). Being exactly on the tolerance
 * is inside it. With a percent tolerance of 0 every difference is outside.
 */
final class VarianceMath
{
    public static function variance(int $expected, int $counted): int
    {
        return $counted - $expected;
    }

    public static function percent(int $expected, int $counted): ?float
    {
        $variance = abs($counted - $expected);

        if ($variance === 0) {
            return 0.0;
        }

        if ($expected <= 0) {
            return null;
        }

        return round($variance / $expected * 100, 2);
    }

    /**
     * @param  float|null  $value  |variance| x unit cost
     */
    public static function exceeds(int $expected, int $counted, float $tolerancePercent, ?float $value, ?float $toleranceValue): bool
    {
        if ($counted === $expected) {
            return false;
        }

        $percent = self::percent($expected, $counted);

        // A one-unit difference on a large count can display as 0.00%.
        if ($tolerancePercent === 0.0 || $percent === null || $percent > $tolerancePercent) {
            return true;
        }

        return $toleranceValue !== null && $value !== null && round($value, 2) > round($toleranceValue, 2);
    }
}
