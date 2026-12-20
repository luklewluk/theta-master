<?php

namespace App\Market;

/**
 * Monday to Friday, no holidays. Option time is counted in calendar days / 365,
 * so the decay over a weekend is three days.
 */
final class TradingCalendar
{
    private const int WEEKLY_DAYS = 42;
    private const int MONTHLY_COUNT = 9;
    private const int LEAPS_YEARS = 2;

    public static function date(string $ymd): \DateTimeImmutable
    {
        return new \DateTimeImmutable($ymd, new \DateTimeZone('UTC'));
    }

    public static function isTradingDay(\DateTimeImmutable $date): bool
    {
        return (int) $date->format('N') <= 5;
    }

    public static function next(\DateTimeImmutable $date): \DateTimeImmutable
    {
        do {
            $date = $date->modify('+1 day');
        } while (!self::isTradingDay($date));

        return $date;
    }

    public static function previous(\DateTimeImmutable $date): \DateTimeImmutable
    {
        do {
            $date = $date->modify('-1 day');
        } while (!self::isTradingDay($date));

        return $date;
    }

    public static function addTradingDays(\DateTimeImmutable $date, int $days): \DateTimeImmutable
    {
        for ($i = 0; $i < abs($days); ++$i) {
            $date = $days > 0 ? self::next($date) : self::previous($date);
        }

        return $date;
    }

    public static function onOrBefore(\DateTimeImmutable $date): \DateTimeImmutable
    {
        return self::isTradingDay($date) ? $date : self::previous($date);
    }

    public static function calendarDays(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) round(($to->getTimestamp() - $from->getTimestamp()) / 86400);
    }

    public static function yearFraction(\DateTimeImmutable $from, \DateTimeImmutable $to): float
    {
        return self::calendarDays($from, $to) / 365;
    }

    /**
     * Listed expiries after today: weekly Fridays, monthly third Fridays and January LEAPS.
     *
     * @return list<\DateTimeImmutable>
     */
    public static function expiries(\DateTimeImmutable $today): array
    {
        $dates = [];

        $friday = $today->modify('next friday');
        while (self::calendarDays($today, $friday) <= self::WEEKLY_DAYS) {
            $dates[] = $friday;
            $friday = $friday->modify('+7 days');
        }

        $month = $today->modify('first day of this month');
        for ($found = 0; $found < self::MONTHLY_COUNT; $month = $month->modify('first day of next month')) {
            $third = self::thirdFriday($month);
            if ($third > $today) {
                $dates[] = $third;
                ++$found;
            }
        }

        $last = end($dates);
        for ($year = (int) $today->format('Y') + 1; $year <= (int) $today->format('Y') + self::LEAPS_YEARS; ++$year) {
            $january = self::thirdFriday(self::date("$year-01-01"));
            if ($january > $last) {
                $dates[] = $january;
            }
        }

        $unique = [];
        foreach ($dates as $date) {
            $unique[$date->format('Y-m-d')] = $date;
        }
        ksort($unique);

        return array_values($unique);
    }

    public static function thirdFriday(\DateTimeImmutable $anyDayOfMonth): \DateTimeImmutable
    {
        return $anyDayOfMonth->modify('first friday of this month')->modify('+14 days');
    }

    public static function isMonthly(\DateTimeImmutable $expiry): bool
    {
        return self::thirdFriday($expiry)->format('Y-m-d') === $expiry->format('Y-m-d');
    }
}
