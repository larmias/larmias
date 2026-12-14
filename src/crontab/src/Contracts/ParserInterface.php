<?php

declare(strict_types=1);

namespace Larmias\Crontab\Contracts;

use DateTimeZone;

interface ParserInterface
{
    /**
     * 解析crontab表达式.
     * @return int[]
     */
    public function parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array;

    /**
     * 验证表达式是否正确.
     */
    public function isValid(string $rule): bool;
}
