<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Listeners;

use Larmias\AsyncQueue\Events\AfterHandle;
use Larmias\AsyncQueue\Events\BeforeHandle;
use Larmias\AsyncQueue\Events\Event;
use Larmias\AsyncQueue\Events\FailedHandle;
use Larmias\AsyncQueue\Events\RetryHandle;
use Larmias\Contracts\Logger\LoggerFactoryInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Event\Contracts\ListenerInterface;

class QueueHandleListener implements ListenerInterface
{
    protected LoggerInterface $logger;

    public function __construct(protected LoggerFactoryInterface $loggerFactory)
    {
        $this->logger = $this->loggerFactory->make('queue');
    }

    public function listen(): array
    {
        return [
            BeforeHandle::class,
            AfterHandle::class,
            FailedHandle::class,
            RetryHandle::class,
        ];
    }

    public function process(object $event): void
    {
        if (!$event instanceof Event) {
            return;
        }

        $handler = $event->message->getHandler();
        $date = date('Y-m-d H:i:s');
        if ($event instanceof BeforeHandle) {
            $this->logger->info(sprintf('[%s] Processing %s.', $date, $handler));
        } else if ($event instanceof AfterHandle) {
            $this->logger->info(sprintf('[%s] Processed %s.', $date, $handler));
        } else if ($event instanceof FailedHandle) {
            $this->logger->error(sprintf('[%s] Failed %s.', $date, $handler));
            $this->logger->error((string)$event->throwable);
        } else if ($event instanceof RetryHandle) {
            $this->logger->info(sprintf('[%s] Retried %s.', $date, $handler));
        }
    }
}