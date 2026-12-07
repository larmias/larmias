<?php

declare(strict_types=1);

namespace Larmias\Constants;

use Larmias\Constants\Traits\GetterTrait;

/**
 * @method static mixed getText(mixed $value, ...$args)
 */
abstract class AbstractConstants
{
    use GetterTrait;

    public static function __callStatic(string $method, array $args)
    {
        return static::getValue($method, $args);
    }
}