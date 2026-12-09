<?php

declare(strict_types=1);

namespace Larmias\Support\Time;

/**
 * 日期（默认序列化格式为 Y-m-d）
 */
class Date extends Moment
{
    /**
     * @var string
     */
    public const DEFAULT_FORMAT = 'Y-m-d';
}
