<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Contracts;

use ArrayAccess;

/**
 * @extends ArrayAccess<int|string, mixed>
 */
interface ModelInterface extends ArrayAccess
{
    /**
     * 实例化模型.
     * @param array<mixed> $data
     */
    public static function make(array $data = []): ModelInterface;
}
