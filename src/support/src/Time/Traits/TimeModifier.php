<?php

declare(strict_types=1);

namespace Larmias\Support\Time\Traits;

use InvalidArgumentException;

use function sprintf;

/**
 * 时间对象修改（原地修改并返回自身）
 */
trait TimeModifier
{
    /**
     * 按修饰符修改时间
     */
    public function modify(string $modifier): static
    {
        $result = $this->dateTime->modify($modifier);
        if ($result === false) {
            throw new InvalidArgumentException('Invalid time modifier: ' . $modifier);
        }

        $this->dateTime = $result;

        return $this;
    }

    public function addSeconds(int $seconds): static
    {
        return $this->modify(sprintf('%+d seconds', $seconds));
    }

    public function subSeconds(int $seconds): static
    {
        return $this->addSeconds(-$seconds);
    }

    public function addMinutes(int $minutes): static
    {
        return $this->modify(sprintf('%+d minutes', $minutes));
    }

    public function subMinutes(int $minutes): static
    {
        return $this->addMinutes(-$minutes);
    }

    public function addHours(int $hours): static
    {
        return $this->modify(sprintf('%+d hours', $hours));
    }

    public function subHours(int $hours): static
    {
        return $this->addHours(-$hours);
    }

    public function addDays(int $days): static
    {
        return $this->modify(sprintf('%+d days', $days));
    }

    public function subDays(int $days): static
    {
        return $this->addDays(-$days);
    }

    public function addMonths(int $months): static
    {
        return $this->modify(sprintf('%+d months', $months));
    }

    public function subMonths(int $months): static
    {
        return $this->addMonths(-$months);
    }

    public function addYears(int $years): static
    {
        return $this->modify(sprintf('%+d years', $years));
    }

    public function subYears(int $years): static
    {
        return $this->addYears(-$years);
    }

    /**
     * 当天 00:00:00
     */
    public function startOfDay(): static
    {
        $this->dateTime = $this->dateTime->setTime(0, 0, 0, 0);

        return $this;
    }

    /**
     * 当天 23:59:59
     */
    public function endOfDay(): static
    {
        $this->dateTime = $this->dateTime->setTime(23, 59, 59, 999999);

        return $this;
    }

    /**
     * 当月第一天 00:00:00
     */
    public function startOfMonth(): static
    {
        $this->dateTime = $this->dateTime
            ->setDate((int)$this->dateTime->format('Y'), (int)$this->dateTime->format('n'), 1)
            ->setTime(0, 0, 0, 0);

        return $this;
    }

    /**
     * 当月最后一天 23:59:59
     */
    public function endOfMonth(): static
    {
        $this->dateTime = $this->dateTime
            ->setDate((int)$this->dateTime->format('Y'), (int)$this->dateTime->format('n'), (int)$this->dateTime->format('t'))
            ->setTime(23, 59, 59, 999999);

        return $this;
    }
}
