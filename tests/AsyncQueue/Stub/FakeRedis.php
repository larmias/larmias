<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\Contracts\Redis\ConnectionInterface;

/**
 * 内存版 Redis，仅实现 async-queue Redis 驱动用到的命令，用于单元测试。
 */
class FakeRedis implements ConnectionInterface
{
    /**
     * @var array<string, array<int, string>>
     */
    public array $lists = [];

    /**
     * @var array<string, array<string, float|int>>
     */
    public array $zsets = [];

    public ?string $lastError = null;

    public ?int $lastBrPopTimeout = null;

    /**
     * @var array<int, array{method: string, args: array}>
     */
    public array $calls = [];

    public function connect(): bool
    {
        return true;
    }

    public function reconnect(): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function getRaw(): mixed
    {
        return $this;
    }

    public function getDatabase(): int
    {
        return 0;
    }

    public function setDatabase(int $db): void
    {
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function lPush(string $key, string $value): int
    {
        $this->lists[$key] ??= [];
        array_unshift($this->lists[$key], $value);
        return count($this->lists[$key]);
    }

    public function rPush(string $key, string $value): int
    {
        $this->lists[$key] ??= [];
        $this->lists[$key][] = $value;
        return count($this->lists[$key]);
    }

    public function lLen(string $key): int
    {
        return count($this->lists[$key] ?? []);
    }

    public function lRem(string $key, string $value, int $count = 0): int
    {
        if (empty($this->lists[$key])) {
            return 0;
        }

        $removed = 0;
        $remaining = [];

        foreach ($this->lists[$key] as $item) {
            if ($item === $value && ($count === 0 || $removed < $count)) {
                $removed++;
                continue;
            }

            $remaining[] = $item;
        }

        $this->lists[$key] = $remaining;

        return $removed;
    }

    public function brPop(string|array $key, int $timeout = 0): array|false
    {
        $this->lastBrPopTimeout = $timeout;
        $keys = is_array($key) ? $key : [$key];
        foreach ($keys as $item) {
            if (!empty($this->lists[$item])) {
                return [$item, array_pop($this->lists[$item])];
            }
        }
        return false;
    }

    public function brPoplPush(string $source, string $destination, int $timeout = 0): string|false
    {
        $this->lastBrPopTimeout = $timeout;
        return $this->rPoplPush($source, $destination);
    }

    public function rpoplpush(string $source, string $destination): string|false
    {
        if (empty($this->lists[$source])) {
            return false;
        }
        $value = array_pop($this->lists[$source]);
        $this->lists[$destination] ??= [];
        array_unshift($this->lists[$destination], $value);
        return $value;
    }

    public function zAdd(string $key, float|int $score, string $member): int
    {
        $exists = isset($this->zsets[$key][$member]);
        $this->zsets[$key][$member] = $score;
        return $exists ? 0 : 1;
    }

    public function zRem(string $key, string $member): int
    {
        if (isset($this->zsets[$key][$member])) {
            unset($this->zsets[$key][$member]);
            return 1;
        }
        return 0;
    }

    public function eval(string $script, array $args, int $keyCount): int|string
    {
        if ($keyCount === 2 && str_contains($script, 'ZRANGEBYSCORE')) {
            [$from, $to, $now] = $args;
            $jobs = $this->zRevRangeByScore($from, (string)$now, '-inf', ['LIMIT' => [0, 100]]);
            foreach ($jobs as $job) {
                $this->lPush($to, $job);
                $this->zRem($from, $job);
            }
            return count($jobs);
        }

        if (str_contains($script, 'LINDEX')) {
            [$processing, $waiting, $reserved, $score] = $args;
            foreach ([$processing, $waiting] as $key) {
                if (!empty($this->lists[$key])) {
                    $job = array_pop($this->lists[$key]);
                    $this->zAdd($reserved, $score, $job);
                    return $job;
                }
            }
            return 0;
        }

        [$reserved, $timeout, $destination, $original, $payload, $score, $requireSource] = $args;
        if ($requireSource && !isset($this->zsets[$reserved][$original])
            && !in_array($original, $this->lists[$timeout] ?? [], true)) {
            return 0;
        }
        if ($score > 0) {
            $this->zAdd($destination, $score, $payload);
        } else {
            $this->lPush($destination, $payload);
        }
        if (!$this->zRem($reserved, $original)) {
            $this->lRem($timeout, $original, 1);
        }
        return 1;
    }

    public function zCard(string $key): int
    {
        return count($this->zsets[$key] ?? []);
    }

    public function zRevRangeByScore(string $key, string $max, string $min, array $options = []): array
    {
        $maxValue = $max === '+inf' ? INF : (float)$max;
        $minValue = $min === '-inf' ? -INF : (float)$min;

        $matched = [];
        foreach ($this->zsets[$key] ?? [] as $member => $score) {
            if ($score >= $minValue && $score <= $maxValue) {
                $matched[(string)$member] = $score;
            }
        }
        arsort($matched);
        $members = array_keys($matched);

        if (isset($options['LIMIT'])) {
            [$offset, $count] = $options['LIMIT'];
            $members = array_slice($members, (int)$offset, (int)$count);
        }

        return $members;
    }

    public function del(string $key): int
    {
        $count = 0;
        foreach (['lists', 'zsets'] as $bucket) {
            if (isset($this->{$bucket}[$key])) {
                unset($this->{$bucket}[$key]);
                $count++;
            }
        }
        return $count;
    }

    public function __call(string $name, array $arguments): mixed
    {
        $this->calls[] = ['method' => $name, 'args' => $arguments];
        return null;
    }
}
