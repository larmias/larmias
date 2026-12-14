<?php

declare(strict_types=1);

namespace Larmias\Crontab;

use Closure;
use InvalidArgumentException;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\LockerFactoryInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Crontab\Contracts\ExecutorInterface;
use Throwable;

use function count;
use function explode;
use function is_array;
use function is_callable;
use function is_object;
use function is_string;
use function Larmias\Support\format_exception;
use function method_exists;
use function sha1;
use function sprintf;
use function time;

abstract class Executor implements ExecutorInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected LockerFactoryInterface $lockerFactory,
        protected TimerInterface $timer,
        protected ?LoggerInterface $logger = null
    ) {
        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    public function handle(Crontab $crontab): void
    {
        if ($crontab->getExecuteTime() <= 0) {
            return;
        }
        $this->runCallback($crontab);
    }

    protected function runInSingleton(Crontab $crontab, Closure $callback): Closure
    {
        return function () use ($crontab, $callback) {
            $locker = $this->lockerFactory->create($crontab->getMutexName(), $this->lockerTtl($crontab));
            if (! $locker->acquire()) {
                $this->logger?->debug(sprintf('Crontab task [%s] skipped: singleton lock is held', $crontab->getName()));
                return;
            }
            try {
                $callback();
            } finally {
                $locker->release();
            }
        };
    }

    protected function runOnOneServer(Crontab $crontab, Closure $callback): Closure
    {
        return function () use ($crontab, $callback) {
            $locker = $this->lockerFactory->create('mutex:crontab' . sha1($crontab->getName() . $crontab->getRule()), $this->lockerTtl($crontab));
            if (! $locker->acquire()) {
                $this->logger?->debug(sprintf('Crontab task [%s] skipped: another server is running it', $crontab->getName()));
                return;
            }
            try {
                $callback();
            } finally {
                $locker->release();
            }
        };
    }

    protected function lockerTtl(Crontab $crontab): int
    {
        // 锁组件的 ttl 单位为毫秒，任务配置以秒为单位
        return $crontab->getMutexExpires() * 1000;
    }

    protected function runCallback(Crontab $crontab): void
    {
        $diff = $crontab->getExecuteTime() - time();
        $this->timer->after($diff > 0 ? $diff * 1000 : 1, function () use ($crontab) {
            $callback = $this->getCallback($crontab);
            if ($crontab->isSingleton()) {
                $callback = $this->runInSingleton($crontab, $callback);
            }
            if ($crontab->isOnOneServer()) {
                $callback = $this->runOnOneServer($crontab, $callback);
            }
            $callback();
        });
    }

    protected function getCallback(Crontab $crontab): Closure
    {
        return function () use ($crontab) {
            $args = [];
            $instance = null;
            try {
                $handler = $crontab->getHandler();
                if (! is_callable($handler)) {
                    [$target, $method, $args] = $this->parseHandler($handler);
                    $instance = is_object($target) ? $target : $this->container->make($target, [], true);
                    $handler = [$instance, $method];
                }

                $result = $this->container->invoke($handler, $args);
                if ($instance !== null && method_exists($instance, 'onFinish')) {
                    $instance->onFinish($crontab, $result);
                }
            } catch (Throwable $e) {
                // onException 自身抛出的异常不能穿透定时器回调
                try {
                    if ($instance !== null && method_exists($instance, 'onException')) {
                        $instance->onException($crontab, $e);
                    } else {
                        $this->logger?->error(format_exception($e));
                    }
                } catch (Throwable $hookException) {
                    $this->logger?->error(format_exception($hookException));
                }
            }
        };
    }

    /**
     * @return array{0: object|string, 1: string, 2: array<int|string, mixed>}
     * @throws InvalidArgumentException
     */
    protected function parseHandler(mixed $handler): array
    {
        if (is_string($handler)) {
            $parts = explode('@', $handler, 2);
            if (count($parts) === 2 && $parts[0] !== '' && $parts[1] !== '') {
                return [$parts[0], $parts[1], []];
            }

            throw new InvalidArgumentException('Invalid crontab handler, expected "Class@method" or [class, method]');
        }

        if (is_array($handler)) {
            $target = $handler[0] ?? null;
            $method = $handler[1] ?? null;
            $args = $handler[2] ?? [];
            if ((is_string($target) || is_object($target)) && is_string($method) && $method !== '' && is_array($args)) {
                return [$target, $method, $args];
            }
        }

        throw new InvalidArgumentException('Invalid crontab handler, expected "Class@method" or [class, method]');
    }
}
