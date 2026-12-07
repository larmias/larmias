<?php

declare(strict_types=1);

namespace Larmias\Support\Time;

class Timestamp extends DateTime
{
    public function castValue(): int
    {
        return $this->getTimestamp();
    }
}