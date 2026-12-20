<?php

namespace App\Pricing\Math;

/**
 * Normal distribution functions. PHP has no erf(), so the CDF uses the
 * double-precision Hart (1968) algorithm and the bivariate CDF uses Genz (2004),
 * both as published in G. West, "Better approximations to cumulative normal
 * functions", Wilmott Magazine, 2005.
 */
final class Normal
{
    private const float SQRT_2PI = 2.5066282746310002;

    private const array GAUSS_WEIGHTS = [
        [0.17132449237917, 0.360761573048138, 0.46791393457269],
        [0.0471753363865118, 0.106939325995318, 0.160078328543346, 0.203167426723066, 0.233492536538355, 0.249147045813403],
        [0.0176140071391521, 0.0406014298003869, 0.0626720483341091, 0.0832767415767048, 0.10193011981724, 0.118194531961518, 0.131688638449177, 0.142096109318382, 0.149172986472604, 0.152753387130726],
    ];

    private const array GAUSS_NODES = [
        [-0.932469514203152, -0.661209386466265, -0.238619186083197],
        [-0.981560634246719, -0.904117256370475, -0.769902674194305, -0.587317954286617, -0.36783149899818, -0.125233408511469],
        [-0.993128599185095, -0.963971927277914, -0.912234428251326, -0.839116971822219, -0.746331906460151, -0.636053680726515, -0.510867001950827, -0.37370608871542, -0.227785851141645, -0.0765265211334973],
    ];

    public static function pdf(float $x): float
    {
        return exp(-0.5 * $x * $x) / self::SQRT_2PI;
    }

    public static function cdf(float $x): float
    {
        $abs = abs($x);
        if ($abs > 37.0) {
            $c = 0.0;
        } else {
            $exponential = exp(-0.5 * $abs * $abs);
            if ($abs < 7.07106781186547) {
                $num = 0.0352624965998911 * $abs + 0.700383064443688;
                $num = $num * $abs + 6.37396220353165;
                $num = $num * $abs + 33.912866078383;
                $num = $num * $abs + 112.079291497871;
                $num = $num * $abs + 221.213596169931;
                $num = $num * $abs + 220.206867912376;
                $den = 0.0883883476483184 * $abs + 1.75566716318264;
                $den = $den * $abs + 16.064177579207;
                $den = $den * $abs + 86.7807322029461;
                $den = $den * $abs + 296.564248779674;
                $den = $den * $abs + 637.333633378831;
                $den = $den * $abs + 793.826512519948;
                $den = $den * $abs + 440.413735824752;
                $c = $exponential * $num / $den;
            } else {
                $build = $abs + 0.65;
                $build = $abs + 4.0 / $build;
                $build = $abs + 3.0 / $build;
                $build = $abs + 2.0 / $build;
                $build = $abs + 1.0 / $build;
                $c = $exponential / $build / self::SQRT_2PI;
            }
        }

        return $x > 0 ? 1.0 - $c : $c;
    }

    /**
     * P(X < x, Y < y) for standard normals with the given correlation.
     */
    public static function bivariateCdf(float $x, float $y, float $correlation): float
    {
        $absRho = abs($correlation);
        $set = $absRho < 0.3 ? 0 : ($absRho < 0.75 ? 1 : 2);
        $weights = self::GAUSS_WEIGHTS[$set];
        $nodes = self::GAUSS_NODES[$set];

        $h = -$x;
        $k = -$y;
        $hk = $h * $k;
        $bvn = 0.0;

        if ($absRho < 0.925) {
            if ($absRho > 0) {
                $hs = ($h * $h + $k * $k) / 2;
                $asr = asin($correlation);
                foreach ($weights as $i => $w) {
                    foreach ([-1.0, 1.0] as $sign) {
                        $sn = sin($asr * ($sign * $nodes[$i] + 1) / 2);
                        $bvn += $w * exp(($sn * $hk - $hs) / (1 - $sn * $sn));
                    }
                }
                $bvn *= $asr / (4 * M_PI);
            }

            return $bvn + self::cdf(-$h) * self::cdf(-$k);
        }

        if ($correlation < 0) {
            $k = -$k;
            $hk = -$hk;
        }

        if ($absRho < 1) {
            $ass = (1 - $correlation) * (1 + $correlation);
            $a = sqrt($ass);
            $bs = ($h - $k) ** 2;
            $c = (4 - $hk) / 8;
            $d = (12 - $hk) / 16;
            $asr = -($bs / $ass + $hk) / 2;
            if ($asr > -100) {
                $bvn = $a * exp($asr) * (1 - $c * ($bs - $ass) * (1 - $d * $bs / 5) / 3 + $c * $d * $ass * $ass / 5);
            }
            if (-$hk < 100) {
                $b = sqrt($bs);
                $bvn -= exp(-$hk / 2) * self::SQRT_2PI * self::cdf(-$b / $a) * $b * (1 - $c * $bs * (1 - $d * $bs / 5) / 3);
            }
            $a /= 2;
            foreach ($weights as $i => $w) {
                foreach ([-1.0, 1.0] as $sign) {
                    $xs = ($a * ($sign * $nodes[$i] + 1)) ** 2;
                    $rs = sqrt(1 - $xs);
                    $asr = -($bs / $xs + $hk) / 2;
                    if ($asr > -100) {
                        $bvn += $a * $w * exp($asr) * (exp(-$hk * (1 - $rs) / (2 * (1 + $rs))) / $rs - (1 + $c * $xs * (1 + $d * $xs)));
                    }
                }
            }
            $bvn = -$bvn / (2 * M_PI);
        }

        if ($correlation > 0) {
            return $bvn + self::cdf(-max($h, $k));
        }

        $bvn = -$bvn;
        if ($k > $h) {
            $bvn += self::cdf($k) - self::cdf($h);
        }

        return $bvn;
    }

    /**
     * Inverse CDF, Acklam's rational approximation refined with one Halley step.
     */
    public static function inverseCdf(float $p): float
    {
        if ($p <= 0.0) {
            return -INF;
        }
        if ($p >= 1.0) {
            return INF;
        }

        static $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.3577518672690, -30.66479806614716, 2.506628277459239];
        static $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
        static $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
        static $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];

        $low = 0.02425;
        if ($p < $low) {
            $q = sqrt(-2 * log($p));
            $x = ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        } elseif ($p <= 1 - $low) {
            $q = $p - 0.5;
            $r = $q * $q;
            $x = ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
        } else {
            $q = sqrt(-2 * log(1 - $p));
            $x = -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1);
        }

        $e = self::cdf($x) - $p;
        $u = $e * self::SQRT_2PI * exp($x * $x / 2);

        return $x - $u / (1 + $x * $u / 2);
    }
}
