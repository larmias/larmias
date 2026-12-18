<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Contracts;

interface CastAttributeInterface
{
    public static function get(ModelInterface $model, mixed $value): mixed;

    public static function set(ModelInterface $model, mixed $value): mixed;
}
