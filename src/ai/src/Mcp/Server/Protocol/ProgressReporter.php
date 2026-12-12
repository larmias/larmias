<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use Larmias\Ai\Mcp\Server\Contracts\NotificationSenderInterface;

/**
 * 向上游发送 notifications/progress。
 */
class ProgressReporter
{
    public function __construct(
        protected ?NotificationSenderInterface $sender,
        protected int|string $progressToken,
    ) {
    }

    public function report(float $progress, ?float $total = null, ?string $message = null): void
    {
        if ($this->sender === null) {
            return;
        }

        $params = ['progressToken' => $this->progressToken, 'progress' => $progress];

        if ($total !== null) {
            $params['total'] = $total;
        }

        if ($message !== null) {
            $params['message'] = $message;
        }

        $this->sender->send([
            'jsonrpc' => '2.0',
            'method' => 'notifications/progress',
            'params' => $params,
        ]);
    }
}
