<?php

declare(strict_types=1);

namespace Larmias\Crontab;

use DateTime;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use Larmias\Crontab\Contracts\ParserInterface;

use function array_map;
use function array_unique;
use function array_unshift;
use function array_values;
use function count;
use function ctype_digit;
use function explode;
use function in_array;
use function is_numeric;
use function is_string;
use function ksort;
use function preg_split;
use function range;
use function sort;
use function str_contains;
use function str_ireplace;
use function time;
use function trim;

class Parser implements ParserInterface
{
    /**
     * 月份英文名（大小写不敏感）.
     * @var array<string, int>
     */
    protected const MONTH_NAMES = [
        'JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
        'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12,
    ];

    /**
     * 星期英文名（大小写不敏感，Sunday=0）.
     * @var array<string, int>
     */
    protected const WEEK_NAMES = [
        'SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6,
    ];

    /**
     *                              0    1    2    3    4    5.
     *                              *    *    *    *    *    *
     *                              -    -    -    -    -    -
     *                              |    |    |    |    |    |
     *                              |    |    |    |    |    +----- day of week (0 - 7) (Sunday=0 or 7)
     *                              |    |    |    |    +----- month (1 - 12)
     *                              |    |    |    +------- day of month (1 - 31)
     *                              |    |    +--------- hour (0 - 23)
     *                              |    +----------- min (0 - 59)
     *                              +------------- sec (0-59)
     * @return int[]
     * @throws Exception
     */
    public function parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array
    {
        try {
            $date = $this->parseDate($rule);
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('Invalid cron rule: ' . $rule, 0, $e);
        }

        $startTime = $this->parseStartTime($startTime);
        $currentDateTime = new DateTime();
        $currentDateTime->setTimestamp($startTime);

        if ($timezone !== null) {
            $currentDateTime->setTimezone(is_string($timezone) ? new DateTimeZone($timezone) : $timezone);
        }

        if (! in_array((int) $currentDateTime->format('i'), $date['minutes'], true)
            || ! in_array((int) $currentDateTime->format('G'), $date['hours'], true)
            || ! in_array((int) $currentDateTime->format('n'), $date['month'], true)
        ) {
            return [];
        }

        $dayMatch = in_array((int) $currentDateTime->format('j'), $date['day'], true);
        $weekMatch = in_array((int) $currentDateTime->format('w'), $date['week'], true);
        // 标准 cron：日与周都被限定时任一命中即执行，否则两组都需命中
        $dateMatch = ($date['day_all'] || $date['week_all'])
            ? ($dayMatch && $weekMatch)
            : ($dayMatch || $weekMatch);
        if (! $dateMatch) {
            return [];
        }

        // 以当前分钟起点为基准，保证 `*/n` 秒位始终落在分钟内的固定偏移上
        $minuteStart = $startTime - (int) $currentDateTime->format('s');
        $result = [];
        foreach ($date['second'] as $second) {
            $result[] = $minuteStart + $second;
        }

        return $result;
    }

    public function isValid(string $rule): bool
    {
        try {
            $this->parseDate($rule);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    protected function parseStartTime(mixed $startTime): int
    {
        if ($startTime === null) {
            $startTime = time();
        }

        if (! is_numeric($startTime)) {
            throw new InvalidArgumentException("\$startTime have to be a valid unix timestamp ({$startTime} given)");
        }
        return (int) $startTime;
    }

    /**
     * @return int[]
     */
    protected function parseSegment(string $string, int $min, int $max): array
    {
        $result = [];
        foreach (explode(',', $string) as $token) {
            $token = trim($token);
            if ($token === '') {
                throw new InvalidArgumentException('Invalid cron segment: empty value');
            }

            foreach ($this->parseToken($token, $min, $max) as $value) {
                $result[$value] = $value;
            }
        }

        ksort($result);

        return array_values($result);
    }

    /**
     * @return int[]
     */
    protected function parseToken(string $token, int $min, int $max): array
    {
        if ($token === '*') {
            return range($min, $max);
        }

        if (str_contains($token, '/')) {
            $parts = explode('/', $token, 2);
            if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
                throw new InvalidArgumentException('Invalid cron step: ' . $token);
            }

            $step = (int) $parts[1];
            if ($step < 1) {
                throw new InvalidArgumentException('Cron step must be greater than 0: ' . $token);
            }

            if ($parts[0] === '*') {
                $start = $min;
                $end = $max;
            } elseif (str_contains($parts[0], '-')) {
                [$start, $end] = $this->parseRange($parts[0], $min, $max);
            } else {
                $start = $this->parseValue($parts[0], $min, $max);
                $end = $max;
            }

            $result = [];
            for ($i = $start; $i <= $end; $i += $step) {
                $result[] = $i;
            }

            return $result;
        }

        if (str_contains($token, '-')) {
            [$start, $end] = $this->parseRange($token, $min, $max);
            return range($start, $end);
        }

        return [$this->parseValue($token, $min, $max)];
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function parseRange(string $range, int $min, int $max): array
    {
        $parts = explode('-', $range, 2);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Invalid cron range: ' . $range);
        }

        $start = $this->parseValue($parts[0], $min, $max);
        $end = $this->parseValue($parts[1], $min, $max);
        if ($start > $end) {
            throw new InvalidArgumentException('Invalid cron range: ' . $range);
        }

        return [$start, $end];
    }

    protected function parseValue(string $value, int $min, int $max): int
    {
        if (! ctype_digit($value)) {
            throw new InvalidArgumentException('Invalid cron value: ' . $value);
        }

        $number = (int) $value;
        if ($number < $min || $number > $max) {
            throw new InvalidArgumentException('Cron value out of range: ' . $value);
        }

        return $number;
    }

    /**
     * @return array<string, mixed>
     */
    protected function parseDate(string $rule): array
    {
        $cron = preg_split('/\s+/', trim($rule)) ?: [];
        if (count($cron) === 5) {
            array_unshift($cron, '0');
        }

        if (count($cron) !== 6) {
            throw new InvalidArgumentException('Invalid cron rule, expected 5 or 6 segments');
        }

        $week = $this->parseSegment($this->replaceNames($cron[5], self::WEEK_NAMES), 0, 7);
        // 标准 cron 中 0 和 7 都表示周日
        $week = array_values(array_unique(array_map(static fn (int $value): int => $value === 7 ? 0 : $value, $week)));
        sort($week);

        return [
            'second' => $this->parseSegment($cron[0], 0, 59),
            'minutes' => $this->parseSegment($cron[1], 0, 59),
            'hours' => $this->parseSegment($cron[2], 0, 23),
            'day' => $this->parseSegment($cron[3], 1, 31),
            'month' => $this->parseSegment($this->replaceNames($cron[4], self::MONTH_NAMES), 1, 12),
            'week' => $week,
            'day_all' => trim($cron[3]) === '*',
            'week_all' => trim($cron[5]) === '*',
        ];
    }

    /**
     * 把月份/星期英文名替换为数字，支持范围、列表与步长组合.
     * @param array<string, int> $map
     */
    protected function replaceNames(string $segment, array $map): string
    {
        return str_ireplace(array_keys($map), array_values($map), $segment);
    }
}
