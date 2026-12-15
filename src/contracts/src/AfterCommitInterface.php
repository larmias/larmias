<?php

declare(strict_types=1);

namespace Larmias\Contracts;

use Closure;

interface AfterCommitInterface
{
    /**
     * Register a callback to run after all active transactions commit.
     *
     * @return bool Whether the callback was registered with an active transaction
     */
    public function afterCommit(Closure $callback): bool;
}
