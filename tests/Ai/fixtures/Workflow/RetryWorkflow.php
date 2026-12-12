<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Closure;
use Larmias\Ai\Workflow\Workflow;
use Throwable;

final class RetryWorkflow extends Workflow
{
    public static int $attempts = 3;

    public static int $delay = 0;

    /**
     * @var null|Closure(Throwable, int): bool
     */
    public static ?Closure $filter = null;

    protected function nodes(): array
    {
        $node = (new RetryNode())->retry(self::$attempts, self::$delay);

        if (self::$filter !== null) {
            $node->retryWhen(self::$filter);
        }

        return [$node];
    }
}
