<?php

declare(strict_types=1);

namespace Larmias\Framework\Events;

use Larmias\Contracts\ApplicationInterface;

class BootApplication
{
    public function __construct(protected ApplicationInterface $app)
    {
    }
}