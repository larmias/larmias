<?php

declare(strict_types=1);

namespace Larmias\Support\Time\Contracts;

use DateTimeInterface;
use DateTimeZone;
use JsonSerializable;
use Larmias\Contracts\Castable;
use Stringable;

/**
 * 时间对象契约
 *
 * 同时约束三件事：能写入数据库（Castable）、能拼成字符串（Stringable）、能进 JSON（JsonSerializable）。
 */
interface TimeInterface extends Stringable, JsonSerializable, Castable
{
    /**
     * 当前时间
     */
    public static function now(?DateTimeZone $timezone = null): static;

    /**
     * 解析任意时间值
     */
    public static function parse(mixed $value, ?DateTimeZone $timezone = null): static;

    /**
     * 解析时间值并指定序列化格式
     */
    public static function from(mixed $value, ?string $format = null): static;

    /**
     * 由时间戳创建
     */
    public static function createFromTimestamp(int $timestamp, ?DateTimeZone $timezone = null): static;

    /**
     * 默认序列化格式
     */
    public static function getDefaultFormat(): string;

    /**
     * 格式化输出
     */
    public function format(?string $format = null): string;

    /**
     * 当前序列化格式
     */
    public function getFormat(): string;

    /**
     * 设置序列化格式
     */
    public function setFormat(string $format): static;

    /**
     * 输出 Y-m-d H:i:s
     */
    public function toDateTimeString(): string;

    /**
     * 输出 Y-m-d
     */
    public function toDateString(): string;

    /**
     * 获取时间戳
     */
    public function getTimestamp(): int;

    /**
     * 获取原生时间对象
     */
    public function toNative(): DateTimeInterface;

    /**
     * 获取时区
     */
    public function getTimezone(): DateTimeZone;

    /**
     * 设置时区
     */
    public function setTimezone(DateTimeZone|string $timezone): static;

    /**
     * 按修饰符修改时间
     */
    public function modify(string $modifier): static;

    public function addSeconds(int $seconds): static;

    public function subSeconds(int $seconds): static;

    public function addMinutes(int $minutes): static;

    public function subMinutes(int $minutes): static;

    public function addHours(int $hours): static;

    public function subHours(int $hours): static;

    public function addDays(int $days): static;

    public function subDays(int $days): static;

    public function addMonths(int $months): static;

    public function subMonths(int $months): static;

    public function addYears(int $years): static;

    public function subYears(int $years): static;

    /**
     * 当天 00:00:00
     */
    public function startOfDay(): static;

    /**
     * 当天 23:59:59
     */
    public function endOfDay(): static;

    /**
     * 当月第一天 00:00:00
     */
    public function startOfMonth(): static;

    /**
     * 当月最后一天 23:59:59
     */
    public function endOfMonth(): static;

    /**
     * 是否相等
     */
    public function eq(mixed $other): bool;

    /**
     * 是否不相等
     */
    public function ne(mixed $other): bool;

    /**
     * 是否晚于
     */
    public function gt(mixed $other): bool;

    /**
     * 是否晚于等于
     */
    public function gte(mixed $other): bool;

    /**
     * 是否早于
     */
    public function lt(mixed $other): bool;

    /**
     * 是否早于等于
     */
    public function lte(mixed $other): bool;

    /**
     * 是否晚于
     */
    public function isAfter(mixed $other): bool;

    /**
     * 是否早于
     */
    public function isBefore(mixed $other): bool;

    /**
     * 是否同一天
     */
    public function isSameDay(mixed $other): bool;

    /**
     * 是否是今天
     */
    public function isToday(): bool;

    /**
     * 相差秒数（正数表示晚于目标时间）
     */
    public function diffInSeconds(mixed $other): int;

    /**
     * 相差天数（正数表示晚于目标时间）
     */
    public function diffInDays(mixed $other): int;
}
