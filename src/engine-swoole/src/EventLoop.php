<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\EventLoopInterface;
use Swoole\Coroutine;
use Swoole\Coroutine\CanceledException;
use Swoole\Event;
use Throwable;
use function array_key_first;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;
use const SWOOLE_EVENT_READ;
use const SWOOLE_EVENT_WRITE;

class EventLoop implements EventLoopInterface
{
    /**
     * 读事件类型
     */
    protected const TYPE_READ = 1;

    /**
     * 写事件类型
     */
    protected const TYPE_WRITE = 2;

    /**
     * 读事件表 fd => [callable, array]
     * @var array<int, array{0: callable, 1: array}>
     */
    protected array $readEvents = [];

    /**
     * 写事件表 fd => [callable, array]
     * @var array<int, array{0: callable, 1: array}>
     */
    protected array $writeEvents = [];

    /**
     * 错误处理器
     * @var callable|null
     */
    protected $errorHandler = null;

    /**
     * 是否正在/已经停止
     * @var bool
     */
    protected bool $stopping = false;

    /**
     * 正在执行回调的 fd
     * @var array<int, bool>
     */
    protected array $running = [];

    /**
     * 回调执行期间又收到事件的 fd（按事件类型分别记录）
     * @var array<int, array<int, bool>>
     */
    protected array $pending = [];

    /**
     * {@inheritdoc}
     */
    public function onReadable($stream, callable $func): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        } elseif (isset($this->writeEvents[$fd])) {
            Event::set($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ | SWOOLE_EVENT_WRITE);
        } else {
            Event::set($stream, fn() => $this->callRead($fd), null, SWOOLE_EVENT_READ);
        }

        $this->readEvents[$fd] = [$func, [$stream]];
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function offReadable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd])) {
            return false;
        }
        unset($this->readEvents[$fd]);
        if (!isset($this->writeEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_WRITE);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function onWritable($stream, callable $func): bool
    {
        $fd = (int)$stream;
        if (!isset($this->readEvents[$fd]) && !isset($this->writeEvents[$fd])) {
            Event::add($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE);
        } elseif (isset($this->readEvents[$fd])) {
            Event::set($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE | SWOOLE_EVENT_READ);
        } else {
            Event::set($stream, null, fn() => $this->callWrite($fd), SWOOLE_EVENT_WRITE);
        }

        $this->writeEvents[$fd] = [$func, [$stream]];
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function offWritable($stream): bool
    {
        $fd = (int)$stream;
        if (!isset($this->writeEvents[$fd])) {
            return false;
        }
        unset($this->writeEvents[$fd]);
        if (!isset($this->readEvents[$fd])) {
            Event::del($stream);
            return true;
        }
        Event::set($stream, null, null, SWOOLE_EVENT_READ);
        return true;
    }

    /**
     * {@inheritdoc}
     */
    public function run(): void
    {
        $this->stopping = false;
        Event::wait();
    }

    /**
     * {@inheritdoc}
     */
    public function stop(): void
    {
        if ($this->stopping) {
            return;
        }
        $this->stopping = true;

        $currentId = Coroutine::getCid();
        foreach (Coroutine::listCoroutines() as $coroutine) {
            if ($coroutine === $currentId) {
                continue;
            }
            Coroutine::cancel($coroutine);
        }
        Event::exit();
    }

    /**
     * 设置错误处理器。用户回调抛出的异常会交给它处理。
     * @param callable|null $errorHandler
     * @return void
     */
    public function setErrorHandler(?callable $errorHandler): void
    {
        $this->errorHandler = $errorHandler;
    }

    /**
     * 当前是否处于停止状态
     * @return bool
     */
    public function isStopping(): bool
    {
        return $this->stopping;
    }

    /**
     * 触发 fd 对应的读回调
     */
    protected function callRead(int $fd): void
    {
        if (isset($this->readEvents[$fd])) {
            [$func, $args] = $this->readEvents[$fd];
            $this->safeCall($fd, self::TYPE_READ, $func, $args);
        }
    }

    /**
     * 触发 fd 对应的写回调
     */
    protected function callWrite(int $fd): void
    {
        if (isset($this->writeEvents[$fd])) {
            [$func, $args] = $this->writeEvents[$fd];
            $this->safeCall($fd, self::TYPE_WRITE, $func, $args);
        }
    }

    /**
     * 在独立协程中安全地调用用户回调，同一 fd 的回调串行执行，异常交给错误处理器。
     * 读写事件分开记录，唤醒时复用当前注册的回调，避免读事件吞掉写事件。
     */
    protected function safeCall(int $fd, int $type, callable $func, array $args = []): void
    {
        if (isset($this->running[$fd])) {
            // 上一次回调尚未结束，按事件类型标记待处理
            $this->pending[$fd][$type] = true;
            return;
        }

        $this->running[$fd] = true;
        Coroutine::create(function () use ($fd, $func, $args): void {
            $currentFunc = $func;
            $currentArgs = $args;
            try {
                while (true) {
                    try {
                        $currentFunc(...$currentArgs);
                    } catch (CanceledException $e) {
                        throw $e;
                    } catch (Throwable $e) {
                        $this->handleError($e);
                    }

                    if ($this->stopping || empty($this->pending[$fd])) {
                        break;
                    }

                    $nextType = (int) array_key_first($this->pending[$fd]);
                    unset($this->pending[$fd][$nextType]);

                    // 事件类型对应的回调可能已被移除，跳过即可
                    $next = $nextType === self::TYPE_READ
                        ? ($this->readEvents[$fd] ?? null)
                        : ($this->writeEvents[$fd] ?? null);
                    if ($next === null) {
                        continue;
                    }
                    [$currentFunc, $currentArgs] = $next;
                }
            } finally {
                unset($this->running[$fd], $this->pending[$fd]);
            }
        });
    }

    /**
     * @param Throwable $e
     * @return void
     */
    protected function handleError(Throwable $e): void
    {
        if ($this->errorHandler === null) {
            println(format_exception($e));
            return;
        }

        ($this->errorHandler)($e);
    }
}
