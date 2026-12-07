<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Events;

use Larmias\AsyncQueue\Contracts\MessageInterface;

class Event
{
    public function __construct(public readonly MessageInterface $message)
    {
    }
}