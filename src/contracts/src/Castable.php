<?php

declare(strict_types=1);

namespace Larmias\Contracts;

interface Castable
{
    public function castValue(): mixed;
}