<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Closure;
use Larmias\Database\DbManager;
use Larmias\Database\Model;
use ReflectionClass;

use function Larmias\Support\class_basename;

/**
 * t_co_log 的模型：creating 事件里再查一次库，用来验证模型事件在事务中复用事务连接.
 *
 * @property int $id
 * @property int $worker
 * @property string $mark
 */
class CoLogModel extends Model
{
    /**
     * creating 事件回调，签名 function(Model): void.
     */
    public static ?Closure $onCreating = null;

    protected ?string $table = 't_co_log';

    protected bool $autoWriteTimestamp = false;

    public static function onCreating(self $model): bool
    {
        if (self::$onCreating !== null) {
            (self::$onCreating)($model);
        }
        return true;
    }

    /**
     * 绕过全局 maker 构造：maker 会经全局 DbManager 的连接池取表结构，
     * 那个池开着 2 秒心跳定时器，会让独立协程运行时无法退出.
     *
     * @param array<mixed> $data
     */
    public static function makeFor(ProxyDbManager $manager, array $data = []): self
    {
        /** @var self $model */
        $model = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $model->name = class_basename(self::class);
        $model->setManager($manager);
        return $model->data($data);
    }
}
