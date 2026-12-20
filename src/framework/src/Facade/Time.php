<?php

declare(strict_types=1);

namespace Larmias\Framework\Facade;

use DateTimeInterface;
use DateTimeZone;
use Larmias\Facade\AbstractFacade;
use Larmias\Support\Time\Moment;

/**
 * @method static Moment now(?DateTimeZone $timezone = null)
 * @method static Moment parse(mixed $value, ?DateTimeZone $timezone = null)
 * @method static Moment from(mixed $value, ?string $format = null)
 * @method static Moment createFromTimestamp(int $timestamp, ?DateTimeZone $timezone = null)
 * @method static string getDefaultFormat()
 * @method static string format(?string $format = null)
 * @method static string getFormat()
 * @method static Moment setFormat(string $format)
 * @method static string toDateTimeString()
 * @method static string toDateString()
 * @method static int getTimestamp()
 * @method static DateTimeInterface toNative()
 * @method static DateTimeZone getTimezone()
 * @method static Moment setTimezone(DateTimeZone|string $timezone)
 * @method static mixed castValue()
 * @method static string jsonSerialize()
 * @method static Moment modify(string $modifier)
 * @method static Moment addSeconds(int $seconds)
 * @method static Moment subSeconds(int $seconds)
 * @method static Moment addMinutes(int $minutes)
 * @method static Moment subMinutes(int $minutes)
 * @method static Moment addHours(int $hours)
 * @method static Moment subHours(int $hours)
 * @method static Moment addDays(int $days)
 * @method static Moment subDays(int $days)
 * @method static Moment addMonths(int $months)
 * @method static Moment subMonths(int $months)
 * @method static Moment addYears(int $years)
 * @method static Moment subYears(int $years)
 * @method static Moment startOfDay()
 * @method static Moment endOfDay()
 * @method static Moment startOfMonth()
 * @method static Moment endOfMonth()
 * @method static bool eq(mixed $other)
 * @method static bool ne(mixed $other)
 * @method static bool gt(mixed $other)
 * @method static bool gte(mixed $other)
 * @method static bool lt(mixed $other)
 * @method static bool lte(mixed $other)
 * @method static bool isAfter(mixed $other)
 * @method static bool isBefore(mixed $other)
 * @method static bool isSameDay(mixed $other)
 * @method static bool isToday()
 * @method static int diffInSeconds(mixed $other)
 * @method static int diffInDays(mixed $other)
 */
class Time extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return Moment::class;
    }

    protected static function alwaysNewInstance(): bool
    {
        return true;
    }
}
