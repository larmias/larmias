<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Concerns;

use Larmias\Engine\Constants;
use Larmias\Engine\Swoole\Coroutine\Waiter;
use function max;

trait HasWaiter
{
    protected Waiter $waiter;

    public function initWaiter(?int $timeout = null): void
    {
        if ($timeout === null) {
            $timeout = max(0, (int)$this->getSettings(Constants::OPTION_MAX_WAIT_TIME, 3));
        }
        $this->waiter = new Waiter($timeout);
    }
}
