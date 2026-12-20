<?php

namespace App\Tests\Pricing;

use App\Pricing\Math\Normal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NormalTest extends TestCase
{
    public function testCdfMatchesReferenceValues(): void
    {
        self::assertEqualsWithDelta(0.5, Normal::cdf(0.0), 1e-15);
        self::assertEqualsWithDelta(0.8413447460685429, Normal::cdf(1.0), 1e-14);
        self::assertEqualsWithDelta(0.9750021048517795, Normal::cdf(1.96), 1e-14);
        self::assertEqualsWithDelta(0.0013498980316301, Normal::cdf(-3.0), 1e-15);
        self::assertEqualsWithDelta(1.279812543885835e-12, Normal::cdf(-7.0), 1e-20);
    }

    public function testInverseCdfRoundTrips(): void
    {
        foreach ([1e-6, 0.01, 0.25, 0.5, 0.75, 0.99, 1 - 1e-6] as $p) {
            self::assertEqualsWithDelta($p, Normal::cdf(Normal::inverseCdf($p)), 1e-12);
        }
    }

    /**
     * Closed forms at the origin: M(0, 0, rho) = 1/4 + asin(rho) / (2 pi).
     */
    #[DataProvider('correlations')]
    public function testBivariateCdfAtOrigin(float $rho): void
    {
        self::assertEqualsWithDelta(0.25 + asin($rho) / (2 * M_PI), Normal::bivariateCdf(0.0, 0.0, $rho), 1e-12);
    }

    #[DataProvider('bivariateCases')]
    public function testBivariateCdfMatchesNumericalIntegration(float $x, float $y, float $rho): void
    {
        self::assertEqualsWithDelta(self::integrate($x, $y, $rho), Normal::bivariateCdf($x, $y, $rho), 1e-9);
    }

    public static function correlations(): iterable
    {
        foreach ([-0.99, -0.95, -0.8, -0.5, -0.2, 0.0, 0.2, 0.5, 0.8, 0.95, 0.99] as $rho) {
            yield (string) $rho => [$rho];
        }
    }

    public static function bivariateCases(): iterable
    {
        foreach ([[-1.0, 0.5], [0.3, -2.0], [1.5, 1.2], [-0.4, -0.7], [2.5, -0.1]] as [$x, $y]) {
            foreach ([-0.96, -0.6, -0.1, 0.25, 0.786, 0.97] as $rho) {
                yield "$x,$y,$rho" => [$x, $y, $rho];
            }
        }
    }

    /**
     * M(x, y, rho) = integral from -inf to x of pdf(u) * N((y - rho u) / sqrt(1 - rho^2)) du, Simpson's rule.
     */
    private static function integrate(float $x, float $y, float $rho): float
    {
        $lower = -12.0;
        $n = 20000;
        $h = ($x - $lower) / $n;
        $f = static fn (float $u): float => Normal::pdf($u) * Normal::cdf(($y - $rho * $u) / sqrt(1 - $rho * $rho));
        $sum = $f($lower) + $f($x);
        for ($i = 1; $i < $n; ++$i) {
            $sum += ($i % 2 ? 4 : 2) * $f($lower + $i * $h);
        }

        return $sum * $h / 3;
    }
}
