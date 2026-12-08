<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Driver;

use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\MessageInterface;
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Events\AfterHandle;
use Larmias\AsyncQueue\Events\BeforeHandle;
use Larmias\AsyncQueue\Events\FailedHandle;
use Larmias\AsyncQueue\Events\RetryHandle;
use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Job;
use Larmias\Contracts\Concurrent\ConcurrentInterface;
use Larmias\Contracts\Concurrent\ParallelInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Contracts\PackerInterface;
use Larmias\Codec\Packer\PhpSerializerPacker;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;
use function Larmias\Collection\data_get;
use function Larmias\Support\format_exception;
use function Larmias\Support\throw_unless;
use function method_exists;
use function array_merge;
use function sleep;

abstract class QueueDriver implements QueueDriverInterface
{
    /**
     * @var array
     */
    protected array $config = [];

    /**
     * @var PackerInterface
     */
    protected PackerInterface $packer;

    /**
     * @var string|null
     */
    protected ?string $queue = null;

    /**
     * @var float|null
     */
    protected ?float $waitTime = null;

    /**
     * @var ConcurrentInterface|null
     */
    protected ?ConcurrentInterface $concurrent = null;

    /**
     * @param ContainerInterface $container
     * @param ContextInterface $context
     * @param EventDispatcherInterface|null $eventDispatcher
     * @param LoggerInterface|null $logger
     * @param array $config
     */
    public function __construct(
        protected ContainerInterface        $container,
        protected ContextInterface          $context,
        protected ?EventDispatcherInterface $eventDispatcher = null,
        protected ?LoggerInterface          $logger = null,
        array                               $config = []
    )
    {
        $this->config = array_merge($this->config, $config);
        $this->packer = new PhpSerializerPacker();
        $this->concurrent = $this->getConcurrent();
        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    /**
     * @param MessageInterface $message
     * @param int $delay
     * @return MessageInterface|null
     */
    public function retry(MessageInterface $message, int $delay = 0): ?MessageInterface
    {
        if ($this->ack($message)) {
            $newMessage = clone $message;
            $newMessage->setMessageId('');
            return $this->push($newMessage, $delay);
        }

        return null;
    }

    /**
     * @param string|null $queue
     * @param float|null $waitTime
     * @return void
     */
    public function consumer(?string $queue = null, ?float $waitTime = null): void
    {
        $this->queue = $queue;
        $this->waitTime = $waitTime;

        if ($this->context->inCoroutine() && !$this->context->inFiber()) {
            $this->coHandle();
        } else {
            $this->handle();
        }
    }

    /**
     * @return void
     */
    public function coHandle(): void
    {
        try {
            if ($this->concurrent) {
                $this->concurrent->create([$this, 'handle']);
            } else {
                /** @var ParallelInterface $parallel */
                $parallel = $this->container->make(ParallelInterface::class, [], true);
                $parallel->add([$this, 'handle'])->wait();
            }
        } catch (Throwable $e) {
            $this->logger?->error(format_exception($e));
        }
    }

    /**
     * @return ConcurrentInterface|null
     */
    protected function getConcurrent(): ?ConcurrentInterface
    {
        if (!$this->context->inCoroutine() || $this->context->inFiber()) {
            return null;
        }

        $concurrentLimit = $this->config['concurrent_limit'] ?? null;
        /** @var ConcurrentInterface|null $concurrent */
        $concurrent = null;

        if ($concurrentLimit) {
            $concurrent = $this->container->make(ConcurrentInterface::class, ['limit' => (int)$concurrentLimit], true);
        }

        return $concurrent;
    }


    /**
     * @return void
     */
    public function handle(): void
    {
        $message = $this->pop($this->waitTime ?? ($this->config['timeout'] ?? 1), $this->queue);
        if (!$this->handleMessage($message)) {
            $this->timespan();
        }
    }

    protected function handleMessage(?MessageInterface $message): bool
    {
        if ($message === null) {
            return false;
        }
        try {
            /** @var JobHandlerInterface $handler */
            $handler = $this->container->make($message->getHandler());
            throw_unless($handler instanceof JobHandlerInterface, QueueException::class, 'handler not instanceof ' . JobHandlerInterface::class);
            $this->eventDispatcher?->dispatch(new BeforeHandle($message));
            $handler->handle(new Job($message, $this));
            $this->eventDispatcher?->dispatch(new AfterHandle($message));
        } catch (Throwable $e) {
            $this->logger?->error(format_exception($e));
            // maxAttempts 为 0 表示不重试，消息直接进入 failed 队列
            if ($message->getAttempts() >= $message->getMaxAttempts()) {
                if (!$this->fail($message)) {
                    $this->logger?->error('消息未能移入 failed 队列: ' . $message->getMessageId());
                    return true;
                }
                $this->eventDispatcher?->dispatch(new FailedHandle($message, $e));
            } else {
                if (!$this->retry($message)) {
                    $this->logger?->error('消息重试入队失败: ' . $message->getMessageId());
                    return true;
                }
                $this->eventDispatcher?->dispatch(new RetryHandle($message, $e));
            }
        }
        return true;
    }

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * @param string|null $name
     * @return string
     */
    protected function getQueueKey(?string $name = null): string
    {
        $name = $name ?: ($this->config['name'] ?? 'default');
        return ($this->config['prefix'] ?? '') . $name;
    }

    /**
     * @return void
     */
    protected function timespan(): void
    {
        $timespan = (int)($this->config['timespan'] ?? 1);
        if ($timespan > 0) {
            sleep($timespan);
        }
    }
}