<?php

declare(strict_types=1);

namespace Larmias\Support\Traits;

use DateInterval;
use DateTime;
use DateTimeInterface;

trait InteractsWithTime
{
    /**
     * @param mixed $delay
     * @return int
     */
    protected function secondsUntil(mixed $delay): int
    {
        if ($delay instanceof DateTimeInterface) {
            $delay = $delay->getTimestamp() - time();
        } elseif ($delay instanceof DateInterval) {
            $delay = DateTime::createFromFormat('U', (string)time())
                    ->add($delay)
                    ->format('U') - time();
        }

        return (int)$delay;
    }
}