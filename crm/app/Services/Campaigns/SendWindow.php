<?php

namespace App\Services\Campaigns;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Hours when advertising may be sent in Colombia (Ley 2300 de 2023, arts. 3 and 5): Monday to Friday 7:00–19:00 and
 * Saturday 8:00–15:00, never on Sundays or public holidays.
 */
class SendWindow
{
    public const TIMEZONE = 'America/Bogota';

    public const LABEL = 'lunes a viernes de 7 a. m. a 7 p. m. y sábados de 8 a. m. a 3 p. m., sin domingos ni festivos';

    public static function isOpen(?CarbonInterface $at = null): bool
    {
        $at = self::local($at);
        $hours = self::hours($at);

        return $hours !== null && $at->hour >= $hours[0] && $at->hour < $hours[1];
    }

    /**
     * The given moment when it is inside the window, otherwise the next opening (UTC).
     */
    public static function nextOpen(?CarbonInterface $at = null): Carbon
    {
        $at = self::local($at);

        while (true) {
            $hours = self::hours($at);
            if ($hours !== null && $at->hour < $hours[1]) {
                return ($at->hour >= $hours[0] ? $at : $at->setTime($hours[0], 0))->utc();
            }
            $at = $at->addDay()->startOfDay();
        }
    }

    /**
     * When a campaign that needs $minutes of sending would finish, counting only the time inside the window (UTC).
     */
    public static function finish(CarbonInterface $from, int $minutes): Carbon
    {
        $at = self::nextOpen($from)->setTimezone(self::TIMEZONE);

        while (true) {
            $closes = $at->copy()->setTime(self::hours($at)[1], 0);
            $left = (int) floor($at->diffInMinutes($closes));
            if ($minutes <= $left) {
                return $at->addMinutes($minutes)->utc();
            }
            $minutes -= $left;
            $at = self::nextOpen($closes)->setTimezone(self::TIMEZONE);
        }
    }

    public static function isHoliday(CarbonInterface $day): bool
    {
        return in_array($day->toDateString(), self::holidays($day->year), true);
    }

    /**
     * Colombian public holidays of a year, with the ones Ley 51 de 1983 moves to the following Monday.
     *
     * @return list<string>
     */
    public static function holidays(int $year): array
    {
        static $cache = [];

        return $cache[$year] ??= (function () use ($year) {
            $days = [];
            foreach (['01-01', '05-01', '07-20', '08-07', '12-08', '12-25'] as $fixed) {
                $days[] = "{$year}-{$fixed}";
            }
            foreach (['01-06', '03-19', '06-29', '08-15', '10-12', '11-01', '11-11'] as $moved) {
                $day = Carbon::parse("{$year}-{$moved}");
                $days[] = ($day->isMonday() ? $day : $day->next(CarbonInterface::MONDAY))->toDateString();
            }
            // Holy Thursday and Friday, Ascension, Corpus Christi and Sacred Heart.
            $easter = self::easter($year);
            foreach ([-3, -2, 43, 64, 71] as $offset) {
                $days[] = $easter->copy()->addDays($offset)->toDateString();
            }

            return $days;
        })();
    }

    /** Gregorian Easter Sunday (Meeus/Jones/Butcher); PHP's easter_date() needs an extension the server may not have. */
    private static function easter(int $year): Carbon
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return Carbon::create($year, intdiv($n, 31), $n % 31 + 1);
    }

    /**
     * @return array{0: int, 1: int}|null opening and closing hour of that day, or null when nothing may be sent
     */
    private static function hours(CarbonInterface $day): ?array
    {
        return match (true) {
            $day->isSunday(), self::isHoliday($day) => null,
            $day->isSaturday() => [8, 15],
            default => [7, 19],
        };
    }

    private static function local(?CarbonInterface $at): Carbon
    {
        return Carbon::instance($at ?? now())->setTimezone(self::TIMEZONE);
    }
}
