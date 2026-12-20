<?php

namespace App\Pricing;

/**
 * Model price and greeks of American options. Greeks are finite differences of the
 * Bjerksund-Stensland closed form, so they include the early-exercise premium.
 */
final class AmericanPricer
{
    public const float MIN_VOL = 0.02;
    private const float DAY = 1 / 365;
    private const float SPOT_STEP = 0.001;
    private const float VOL_STEP = 0.005;
    private const float RATE_STEP = 0.0001;

    public static function price(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol): float
    {
        return BjerksundStensland::price($right, $spot, $strike, $t, $r, $r - $q, max($vol, self::MIN_VOL));
    }

    /**
     * Price plus first-order greeks and gamma. With $full, also the second- and third-order greeks.
     */
    public static function greeks(OptionRight $right, float $spot, float $strike, float $t, float $r, float $q, float $vol, bool $full = false): Greeks
    {
        if ($t <= 0.0) {
            $itm = $right->intrinsic($spot, $strike) > 0;
            $delta = $itm ? (OptionRight::Call === $right ? 1.0 : -1.0) : 0.0;

            return new Greeks(price: $right->intrinsic($spot, $strike), delta: $delta);
        }

        $vol = max($vol, self::MIN_VOL);
        $p = static fn (float $s, float $time, float $v, float $rate = 0.0, float $div = 0.0): float => BjerksundStensland::price($right, $s, $strike, $time, $r + $rate, $r + $rate - $q - $div, $v);

        $h = $spot * self::SPOT_STEP;
        $hv = self::VOL_STEP;
        $hr = self::RATE_STEP;
        $t1 = max($t - self::DAY, 0.0);

        $p0 = $p($spot, $t, $vol);
        $pUp = $p($spot + $h, $t, $vol);
        $pDn = $p($spot - $h, $t, $vol);
        $pVu = $p($spot, $t, $vol + $hv);
        $pVd = $p($spot, $t, $vol - $hv);
        $pT = $p($spot, $t1, $vol);

        $delta = ($pUp - $pDn) / (2 * $h);
        $gamma = ($pUp - 2 * $p0 + $pDn) / ($h * $h);
        $vega = ($pVu - $pVd) / (2 * $hv) / 100;
        $theta = $pT - $p0;
        $rho = ($p($spot, $t, $vol, $hr) - $p($spot, $t, $vol, -$hr)) / (2 * $hr) / 100;
        $psi = ($p($spot, $t, $vol, 0.0, $hr) - $p($spot, $t, $vol, 0.0, -$hr)) / (2 * $hr) / 100;
        $lambda = $p0 > 1e-6 ? $delta * $spot / $p0 : null;

        if (!$full) {
            return new Greeks($p0, $delta, $gamma, $theta, $vega, $rho, $psi, $lambda);
        }

        $pUpVu = $p($spot + $h, $t, $vol + $hv);
        $pDnVu = $p($spot - $h, $t, $vol + $hv);
        $pUpVd = $p($spot + $h, $t, $vol - $hv);
        $pDnVd = $p($spot - $h, $t, $vol - $hv);
        $pUp2 = $p($spot + 2 * $h, $t, $vol);
        $pDn2 = $p($spot - 2 * $h, $t, $vol);
        $pVu2 = $p($spot, $t, $vol + 2 * $hv);
        $pVd2 = $p($spot, $t, $vol - 2 * $hv);
        $pTUp = $p($spot + $h, $t1, $vol);
        $pTDn = $p($spot - $h, $t1, $vol);
        $pTVu = $p($spot, $t1, $vol + $hv);
        $pTVd = $p($spot, $t1, $vol - $hv);

        $gammaVu = ($pUpVu - 2 * $pVu + $pDnVu) / ($h * $h);
        $gammaVd = ($pUpVd - 2 * $pVd + $pDnVd) / ($h * $h);

        return new Greeks(
            price: $p0,
            delta: $delta,
            gamma: $gamma,
            theta: $theta,
            vega: $vega,
            rho: $rho,
            psi: $psi,
            lambda: $lambda,
            vanna: ($pUpVu - $pDnVu - $pUpVd + $pDnVd) / (4 * $h * $hv) / 100,
            charm: ($pTUp - $pTDn) / (2 * $h) - $delta,
            vomma: ($pVu - 2 * $p0 + $pVd) / ($hv * $hv) / 1e4,
            veta: ($pTVu - $pTVd) / (2 * $hv) / 100 - $vega,
            speed: ($pUp2 - 2 * $pUp + 2 * $pDn - $pDn2) / (2 * $h ** 3),
            zomma: ($gammaVu - $gammaVd) / (2 * $hv) / 100,
            color: ($pTUp - 2 * $pT + $pTDn) / ($h * $h) - $gamma,
            ultima: ($pVu2 - 2 * $pVu + 2 * $pVd - $pVd2) / (2 * $hv ** 3) / 1e6,
        );
    }
}
