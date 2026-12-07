<?php

declare(strict_types=1);

namespace Larmias\Log\Events;

class LogWrite
{
    public function __construct(public string $name, public array $logs)
    {
    }
}