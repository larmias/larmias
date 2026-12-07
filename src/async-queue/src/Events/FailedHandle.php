<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Events;

use Larmias\AsyncQueue\Contracts\MessageInterface;
use Throwable;

class FailedHandle extends Event
{
    public function __construct(MessageInterface $message, public readonly Throwable $throwable)
    {
        parent::__construct($message);
    }
}