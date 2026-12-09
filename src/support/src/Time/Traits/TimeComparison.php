<?php

declare(strict_types=1);

namespace Larmias\Support\Time\Traits;

/**
 * 时间对象比较
 */
trait TimeComparison
{
    /**
     * 是否相等
     */
    public function eq(mixed $other): bool
    {
        return $this->compareTo($other) === 0;
    }

    /**
     * 是否不相等
     */
    public function ne(mixed $other): bool
    {
        return $this->compareTo($other) !== 0;
    }

    /**
     * 是否晚于
     */
    public function gt(mixed $other): bool
    {
        return $this->compareTo($other) > 0;
    }

    /**
     * 是否晚于等于
     */
    public function gte(mixed $other): bool
    {
        return $this->compareTo($other) >= 0;
    }

    /**
     * 是否早于
     */
    public function lt(mixed $other): bool
    {
        return $this->compareTo($other) < 0;
    }

    /**
     * 是否早于等于
     */
    public function lte(mixed $other): bool
    {
        return $this->compareTo($other) <= 0;
    }

    /**
     * 是否晚于
     */
    public function isAfter(mixed $other): bool
    {
        return $this->gt($other);
    }

    /**
     * 是否早于
     */
    public function isBefore(mixed $other): bool
    {
        return $this->lt($other);
    }

    /**
     * 是否同一天
     */
    public function isSameDay(mixed $other): bool
    {
        return $this->toDateString() === static::parse($other, $this->getTimezone())->setTimezone($this->getTimezone())->toDateString();
    }

    /**
     * 是否是今天
     */
    public function isToday(): bool
    {
        return $this->isSameDay(static::now());
    }

    /**
     * 相差秒数（正数表示晚于目标时间）
     */
    public function diffInSeconds(mixed $other): int
    {
        return $this->getTimestamp() - static::from($other)->getTimestamp();
    }

    /**
     * 相差天数（正数表示晚于目标时间）
     */
    public function diffInDays(mixed $other): int
    {
        $diff = $this->dateTime->diff(static::from($other)->dateTime);

        return (int)$diff->days * ($diff->invert ? 1 : -1);
    }

    /**
     * 比较两个时间，返回 -1 / 0 / 1
     */
    protected function compareTo(mixed $other): int
    {
        return $this->dateTime <=> static::from($other)->dateTime;
    }
}
