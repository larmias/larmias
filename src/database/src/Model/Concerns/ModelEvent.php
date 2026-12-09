<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Closure;
use Larmias\Database\Model;
use Larmias\Stringable\Str;

use function array_key_exists;
use function array_reverse;
use function class_exists;
use function class_parents;
use function is_array;
use function is_object;
use function method_exists;

trait ModelEvent
{
    /**
     * 是否需要事件响应
     * @var bool
     */
    protected bool $withEvent = true;

    /**
     * 观察者注册表：模型类 => 观察者（类名 / 实例 / 工厂）
     * @var array
     */
    protected static array $observers = [];

    /**
     * 已解析的观察者缓存：模型类 => 实例列表
     * @var array
     */
    protected static array $resolvedObservers = [];

    /**
     * 注册模型观察者
     *
     * 支持类名、实例、闭包工厂，可一次注册多个；注册在父类上的观察者同样对子类生效。
     *
     * @param string|object|array $observers
     * @return void
     */
    public static function observe(string|object|array $observers): void
    {
        $items = is_array($observers) ? $observers : [$observers];

        foreach ($items as $observer) {
            static::$observers[static::class][] = $observer;
        }

        static::$resolvedObservers = [];
    }

    /**
     * 清除当前模型的观察者
     * @return void
     */
    public static function clearObservers(): void
    {
        unset(static::$observers[static::class]);
        static::$resolvedObservers = [];
    }

    /**
     * 清空所有模型的观察者
     * @return void
     */
    public static function flushObservers(): void
    {
        static::$observers = [];
        static::$resolvedObservers = [];
    }

    /**
     * 设置当前操作是否需要事件响应
     * @param bool $withEvent
     * @return Model|ModelEvent
     */
    public function withEvent(bool $withEvent): self
    {
        $this->withEvent = $withEvent;
        return $this;
    }

    /**
     * 触发事件
     *
     * 顺序：观察者（按注册顺序）→ 模型静态 on{Event} 方法；任一返回 false 立即中断。
     *
     * @param string $event
     * @return bool
     */
    public function fireEvent(string $event): bool
    {
        if (!$this->withEvent) {
            return true;
        }

        foreach ($this->resolveObservers() as $observer) {
            if (!method_exists($observer, $event)) {
                continue;
            }

            if ($observer->{$event}($this) === false) {
                return false;
            }
        }

        $method = 'on' . Str::studly($event);

        if (method_exists(static::class, $method) && call_user_func([static::class, $method], $this) === false) {
            return false;
        }

        return true;
    }

    /**
     * 解析当前模型的观察者（含父类注册）
     * @return array
     */
    protected function resolveObservers(): array
    {
        $class = static::class;

        if (array_key_exists($class, static::$resolvedObservers)) {
            return static::$resolvedObservers[$class];
        }

        $classes = array_reverse(class_parents($class));
        $classes[] = static::class;

        $observers = [];

        foreach ($classes as $class) {
            if (empty(static::$observers[$class])) {
                continue;
            }

            foreach (static::$observers[$class] as $observer) {
                $instance = $this->makeObserver($observer);

                if ($instance !== null) {
                    $observers[] = $instance;
                }
            }
        }

        return static::$resolvedObservers[$class] = $observers;
    }

    /**
     * 实例化观察者
     * @param string|object $observer
     * @return object|null
     */
    protected function makeObserver(string|object $observer): ?object
    {
        if ($observer instanceof Closure) {
            return $observer();
        }

        if (is_object($observer)) {
            return $observer;
        }

        return class_exists($observer) ? new $observer() : null;
    }
}
