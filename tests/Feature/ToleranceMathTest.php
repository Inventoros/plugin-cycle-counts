<?php

declare(strict_types=1);

namespace Inventoros\Plugins\CycleCounts\Tests\Feature;

use Inventoros\Plugins\CycleCounts\Services\VarianceMath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ToleranceMathTest extends TestCase
{
    public function test_variance_is_counted_minus_expected(): void
    {
        $this->assertSame(-3, VarianceMath::variance(10, 7));
        $this->assertSame(4, VarianceMath::variance(0, 4));
        $this->assertSame(0, VarianceMath::variance(12, 12));
    }

    public function test_percent_is_relative_to_expected_and_rounded(): void
    {
        $this->assertSame(30.0, VarianceMath::percent(10, 7));
        $this->assertSame(33.33, VarianceMath::percent(3, 2));
        $this->assertSame(0.0, VarianceMath::percent(0, 0));
        $this->assertNull(VarianceMath::percent(0, 5), 'any stock where none was expected is infinitely far off');
    }

    /**
     * @return array<string, array{0: int, 1: int, 2: float, 3: float|null, 4: float|null, 5: bool}>
     */
    public static function cases(): array
    {
        return [
            'exact count' => [100, 100, 0.0, null, null, false],
            'inside percent' => [100, 104, 5.0, null, null, false],
            'exactly on the percent is inside' => [100, 95, 5.0, null, null, false],
            'just over the percent' => [100, 94, 5.0, null, null, true],
            'zero tolerance flags any difference' => [1000, 999, 0.0, null, null, true],
            'shortage rounds to zero percent' => [100000, 99999, 0.0, null, null, true],
            'overage rounds to zero percent' => [100000, 100001, 0.0, null, null, true],
            'small variance under a nonzero tolerance' => [100000, 100001, 0.01, null, null, false],
            'nothing expected, some found' => [0, 1, 50.0, null, null, true],
            'nothing expected, nothing found' => [0, 0, 0.0, null, null, false],
            'inside percent but over value' => [1000, 990, 5.0, 25.0, 20.0, true],
            'inside percent, value exactly on the limit' => [1000, 990, 5.0, 20.0, 20.0, false],
            'inside percent, no cost known' => [1000, 990, 5.0, null, 20.0, false],
            'value test off' => [1000, 990, 5.0, 999.0, null, false],
        ];
    }

    #[DataProvider('cases')]
    public function test_the_tolerance_rule(int $expected, int $counted, float $percent, ?float $value, ?float $limit, bool $outside): void
    {
        $this->assertSame($outside, VarianceMath::exceeds($expected, $counted, $percent, $value, $limit));
    }
}
