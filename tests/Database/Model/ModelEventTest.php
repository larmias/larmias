<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use Larmias\Database\Model;
use LarmiasTest\Database\TestCase;
use Throwable;

use function array_filter;
use function array_values;
use function bin2hex;
use function random_bytes;
use function str_starts_with;

/**
 * 事件顺序记录器
 */
class EventLog
{
    /**
     * @var string[]
     */
    public static array $entries = [];

    /**
     * @return void
     */
    public static function reset(): void
    {
        static::$entries = [];
    }

    /**
     * @param string $entry
     * @return void
     */
    public static function add(string $entry): void
    {
        static::$entries[] = $entry;
    }

    /**
     * @param string|null $prefix
     * @return string[]
     */
    public static function entries(?string $prefix = null): array
    {
        if ($prefix === null) {
            return static::$entries;
        }

        return array_values(array_filter(static::$entries, fn($item) => str_starts_with($item, $prefix)));
    }
}

/**
 * 事件测试模型
 */
class EventUserModel extends Model
{
    /**
     * @var string|null
     */
    protected ?string $table = 't_user';

    /**
     * @var array
     */
    protected array $cast = ['integral' => 'int'];

    /**
     * @var bool
     */
    public static bool $blockSaving = false;

    /**
     * @var bool
     */
    public static bool $blockCreating = false;

    /**
     * @var bool
     */
    public static bool $blockUpdating = false;

    /**
     * @var bool
     */
    public static bool $blockDeleting = false;

    /**
     * 重置静态状态
     * @return void
     */
    public static function resetState(): void
    {
        static::$blockSaving = false;
        static::$blockCreating = false;
        static::$blockUpdating = false;
        static::$blockDeleting = false;
    }

    /**
     * @param self $model
     * @return bool
     */
    public static function onSaving(self $model): bool
    {
        EventLog::add('model:onSaving');
        return !static::$blockSaving;
    }

    /**
     * @param self $model
     * @return void
     */
    public static function onSaved(self $model): void
    {
        EventLog::add('model:onSaved');
    }

    /**
     * @param self $model
     * @return bool
     */
    public static function onCreating(self $model): bool
    {
        EventLog::add('model:onCreating');
        return !static::$blockCreating;
    }

    /**
     * @param self $model
     * @return void
     */
    public static function onCreated(self $model): void
    {
        EventLog::add('model:onCreated');
    }

    /**
     * @param self $model
     * @return bool
     */
    public static function onUpdating(self $model): bool
    {
        EventLog::add('model:onUpdating');
        return !static::$blockUpdating;
    }

    /**
     * @param self $model
     * @return void
     */
    public static function onUpdated(self $model): void
    {
        EventLog::add('model:onUpdated');
    }

    /**
     * @param self $model
     * @return bool
     */
    public static function onDeleting(self $model): bool
    {
        EventLog::add('model:onDeleting');
        return !static::$blockDeleting;
    }

    /**
     * @param self $model
     * @return void
     */
    public static function onDeleted(self $model): void
    {
        EventLog::add('model:onDeleted');
    }

    /**
     * @param self $model
     * @return void
     */
    public static function onRetrieved(self $model): void
    {
        EventLog::add('model:onRetrieved');
    }
}

/**
 * 子模型：验证父类注册的观察者同样生效
 */
class EventChildModel extends EventUserModel
{
}

/**
 * 记录事件的观察者
 */
class EventObserver
{
    /**
     * @var string[]
     */
    public array $events = [];

    /**
     * @param string $tag
     * @param string|null $blockEvent 返回 false 的事件名
     */
    public function __construct(public string $tag = 'observer', public ?string $blockEvent = null)
    {
    }

    /**
     * @param string $event
     * @return bool
     */
    public function hit(string $event): bool
    {
        $this->events[] = $event;
        EventLog::add($this->tag . ':' . $event);

        return $this->blockEvent !== $event;
    }

    /**
     * @param EventUserModel $model
     * @return bool
     */
    public function saving(EventUserModel $model): bool
    {
        return $this->hit('saving');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function saved(EventUserModel $model): void
    {
        $this->hit('saved');
    }

    /**
     * @param EventUserModel $model
     * @return bool
     */
    public function creating(EventUserModel $model): bool
    {
        return $this->hit('creating');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function created(EventUserModel $model): void
    {
        $this->hit('created');
    }

    /**
     * @param EventUserModel $model
     * @return bool
     */
    public function updating(EventUserModel $model): bool
    {
        return $this->hit('updating');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function updated(EventUserModel $model): void
    {
        $this->hit('updated');
    }

    /**
     * @param EventUserModel $model
     * @return bool
     */
    public function deleting(EventUserModel $model): bool
    {
        return $this->hit('deleting');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function deleted(EventUserModel $model): void
    {
        $this->hit('deleted');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function retrieved(EventUserModel $model): void
    {
        $this->hit('retrieved');
    }
}

/**
 * 只实现 saved 方法的观察者
 */
class SavedOnlyObserver
{
    /**
     * @var string[]
     */
    public array $events = [];

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function saved(EventUserModel $model): void
    {
        $this->events[] = 'saved';
    }
}

/**
 * 在事件里修改属性的观察者
 */
class MutateObserver
{
    /**
     * @param EventUserModel $model
     * @return void
     */
    public function updating(EventUserModel $model): void
    {
        $model->setAttribute('integral', 11);
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function saving(EventUserModel $model): void
    {
        $model->setAttribute('balance', 3.5);
    }
}

/**
 * 记录 getChanges 与 wasRecentlyCreated 的观察者
 */
class InspectObserver extends EventObserver
{
    /**
     * @var array
     */
    public array $captured = [];

    /**
     * @param EventUserModel $model
     * @return bool
     */
    public function creating(EventUserModel $model): bool
    {
        $this->captured['creating_created'] = $model->wasRecentlyCreated();
        return $this->hit('creating');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function created(EventUserModel $model): void
    {
        $this->captured['created_created'] = $model->wasRecentlyCreated();
        $this->captured['created'] = $model->getChanges();
        $this->hit('created');
    }

    /**
     * @param EventUserModel $model
     * @return void
     */
    public function updated(EventUserModel $model): void
    {
        $this->captured['updated'] = $model->getChanges();
        $this->hit('updated');
    }
}

class ModelEventTest extends TestCase
{
    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        Model::flushObservers();
        EventUserModel::resetState();
        EventLog::reset();
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        $this->cleanup();

        try {
            Model::flushObservers();
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    /**
     * 清理测试数据
     * @return void
     */
    protected function cleanup(): void
    {
        try {
            EventUserModel::where('username', 'like', 'evt_%')->delete();
        } catch (Throwable) {
        }
    }

    /**
     * @return string
     */
    protected function newUsername(): string
    {
        return 'evt_' . bin2hex(random_bytes(5));
    }

    /**
     * @param array $data
     * @return EventUserModel
     */
    protected function newModel(array $data = []): EventUserModel
    {
        return EventUserModel::make(array_merge([
            'username' => $this->newUsername(),
            'password' => '123456',
            'integral' => 0,
        ], $data));
    }

    /**
     * @param EventUserModel $model
     * @return int
     */
    protected function countByUsername(EventUserModel $model): int
    {
        return (int)EventUserModel::where('username', $model->getDataValue('username'))->count();
    }

    /**
     * @return void
     */
    public function testObserverReceivesInsertEvents(): void
    {
        $observer = new EventObserver('o1');
        EventUserModel::observe($observer);

        $this->assertTrue($this->newModel()->save());

        $this->assertSame(['saving', 'creating', 'created', 'saved'], $observer->events);
    }

    /**
     * 触发顺序：观察者 → 模型静态方法
     * @return void
     */
    public function testObserverRunsBeforeStaticModelEvents(): void
    {
        EventUserModel::observe(new EventObserver('o1'));

        $this->assertTrue($this->newModel()->save());

        $this->assertSame([
            'o1:saving',
            'model:onSaving',
            'o1:creating',
            'model:onCreating',
            'o1:created',
            'model:onCreated',
            'o1:saved',
            'model:onSaved',
        ], EventLog::entries());
    }

    /**
     * @return void
     */
    public function testStaticModelEventsWithoutObservers(): void
    {
        $this->assertTrue($this->newModel()->save());

        $this->assertSame([
            'model:onSaving',
            'model:onCreating',
            'model:onCreated',
            'model:onSaved',
        ], EventLog::entries());
    }

    /**
     * @return void
     */
    public function testObserverBlocksCreating(): void
    {
        $observer = new EventObserver('o1', 'creating');
        EventUserModel::observe($observer);

        $model = $this->newModel();
        $this->assertFalse($model->save());
        $this->assertSame(['saving', 'creating'], $observer->events);
        $this->assertFalse($model->isExists());
        $this->assertSame(0, $this->countByUsername($model));
    }

    /**
     * @return void
     */
    public function testObserverBlocksSaving(): void
    {
        $observer = new EventObserver('o1', 'saving');
        EventUserModel::observe($observer);

        $model = $this->newModel();
        $this->assertFalse($model->save());
        $this->assertSame(['saving'], $observer->events);
        $this->assertSame(0, $this->countByUsername($model));
    }

    /**
     * @return void
     */
    public function testObserverBlocksUpdating(): void
    {
        $model = $this->newModel(['integral' => 1]);
        $this->assertTrue($model->save());

        EventUserModel::observe(new EventObserver('o1', 'updating'));

        $this->assertFalse($model->save(['integral' => 5]));
        $this->assertTrue($model->isExists());
        $this->assertSame(1, (int)$model->fresh()->getDataValue('integral'));
    }

    /**
     * @return void
     */
    public function testObserverBlocksDeleting(): void
    {
        $model = $this->newModel();
        $this->assertTrue($model->save());

        EventUserModel::observe(new EventObserver('o1', 'deleting'));

        $this->assertFalse($model->delete());
        $this->assertTrue($model->isExists());
        $this->assertSame(1, $this->countByUsername($model));
    }

    /**
     * 后置事件返回 false 不改变结果
     * @return void
     */
    public function testAfterEventReturnFalseDoesNotBlock(): void
    {
        EventUserModel::observe(new EventObserver('o1', 'created'));

        $model = $this->newModel();
        $this->assertTrue($model->save());
        $this->assertTrue($model->isExists());
    }

    /**
     * @return void
     */
    public function testDeleteEventsAndExistsState(): void
    {
        $model = $this->newModel();
        $this->assertTrue($model->save());

        EventLog::reset();
        $observer = new EventObserver('o1');
        EventUserModel::observe($observer);

        $this->assertTrue($model->delete());
        $this->assertFalse($model->isExists());
        $this->assertSame(['deleting', 'deleted'], $observer->events);
        $this->assertSame(['o1:deleting', 'model:onDeleting', 'o1:deleted', 'model:onDeleted'], EventLog::entries());
    }

    /**
     * @return void
     */
    public function testStaticDeletingBlocksDelete(): void
    {
        $model = $this->newModel();
        $this->assertTrue($model->save());

        EventUserModel::$blockDeleting = true;
        $this->assertFalse($model->delete());
        $this->assertTrue($model->isExists());
    }

    /**
     * 静默保存跳过全部事件
     * @return void
     */
    public function testQuietSaveSkipsEvents(): void
    {
        $observer = new EventObserver('o1');
        EventUserModel::observe($observer);

        $model = $this->newModel();
        $this->assertTrue($model->saveQuietly());

        $this->assertSame([], EventLog::entries());
        $this->assertSame([], $observer->events);
        $this->assertTrue($model->isExists());
    }

    /**
     * @return void
     */
    public function testWithEventToggle(): void
    {
        EventUserModel::observe(new EventObserver('o1'));

        $this->assertTrue($this->newModel()->withEvent(false)->save());
        $this->assertSame([], EventLog::entries());

        EventLog::reset();
        $this->assertTrue($this->newModel()->withEvent(true)->save());
        $this->assertNotEmpty(EventLog::entries());
    }

    /**
     * @return void
     */
    public function testWithoutEventsRestoresFlag(): void
    {
        $observer = new EventObserver('o1');
        EventUserModel::observe($observer);

        $model = $this->newModel();
        $this->assertTrue($model->withoutEvents(fn() => $model->save()));
        $this->assertSame([], $observer->events);

        $this->assertTrue($model->save(['integral' => 3]));
        $this->assertSame(['saving', 'updating', 'updated', 'saved'], $observer->events);
    }

    /**
     * @return void
     */
    public function testMultipleObserversInRegistrationOrder(): void
    {
        EventUserModel::observe([new EventObserver('o1'), new EventObserver('o2')]);

        $this->assertTrue($this->newModel()->save());

        $this->assertSame([
            'o1:saving',
            'o2:saving',
            'model:onSaving',
        ], array_slice(EventLog::entries(), 0, 3));
    }

    /**
     * @return void
     */
    public function testObserveByClassName(): void
    {
        EventUserModel::observe(EventObserver::class);

        $this->assertTrue($this->newModel()->save());

        $this->assertSame([
            'observer:saving',
            'model:onSaving',
            'observer:creating',
            'model:onCreating',
            'observer:created',
            'model:onCreated',
            'observer:saved',
            'model:onSaved',
        ], EventLog::entries());
    }

    /**
     * 工厂只在首次解析时调用
     * @return void
     */
    public function testObserverFactoryCreatedOnce(): void
    {
        $count = 0;
        $observer = new EventObserver('o1');

        EventUserModel::observe(function () use (&$count, $observer) {
            $count++;
            return $observer;
        });

        $model = $this->newModel();
        $this->assertTrue($model->save());
        $this->assertTrue($model->save(['integral' => 2]));

        $this->assertSame(1, $count);
        $this->assertSame(['saving', 'creating', 'created', 'saved', 'saving', 'updating', 'updated', 'saved'], $observer->events);
    }

    /**
     * 不存在的观察者类被忽略
     * @return void
     */
    public function testInvalidObserverClassIsIgnored(): void
    {
        EventUserModel::observe('LarmiasTest\\Database\\Model\\NotExistsObserver');

        $this->assertTrue($this->newModel()->save());
        $this->assertSame(['model:onSaving', 'model:onCreating', 'model:onCreated', 'model:onSaved'], EventLog::entries());
    }

    /**
     * 未实现该事件的观察者方法被跳过
     * @return void
     */
    public function testObserverWithoutEventMethodIsSkipped(): void
    {
        $observer = new SavedOnlyObserver();
        EventUserModel::observe($observer);

        $this->assertTrue($this->newModel()->save());

        $this->assertSame(['saved'], $observer->events);
    }

    /**
     * @return void
     */
    public function testClearObservers(): void
    {
        EventUserModel::observe(new EventObserver('o1'));
        EventUserModel::clearObservers();

        $this->assertTrue($this->newModel()->save());
        $this->assertSame([], EventLog::entries('o1:'));
    }

    /**
     * @return void
     */
    public function testFlushObservers(): void
    {
        EventUserModel::observe(new EventObserver('o1'));
        Model::flushObservers();

        $this->assertTrue($this->newModel()->save());
        $this->assertSame([], EventLog::entries('o1:'));
        $this->assertNotEmpty(EventLog::entries('model:'));
    }

    /**
     * 父类注册的观察者对子类生效
     * @return void
     */
    public function testParentObserverAppliesToChildModel(): void
    {
        EventUserModel::observe(new EventObserver('o1'));

        $child = EventChildModel::make([
            'username' => $this->newUsername(),
            'password' => '123456',
        ]);
        $this->assertTrue($child->save());

        $this->assertSame([
            'o1:saving',
            'model:onSaving',
            'o1:creating',
            'model:onCreating',
            'o1:created',
            'model:onCreated',
            'o1:saved',
            'model:onSaved',
        ], EventLog::entries());
    }

    /**
     * @return void
     */
    public function testRetrievedEvent(): void
    {
        $model = $this->newModel();
        $this->assertTrue($model->saveQuietly());

        EventLog::reset();
        $observer = new EventObserver('o1');
        EventUserModel::observe($observer);

        $found = EventUserModel::where('username', $model->getDataValue('username'))->first();

        $this->assertNotNull($found);
        $this->assertSame(['retrieved'], $observer->events);
        $this->assertSame(['o1:retrieved', 'model:onRetrieved'], EventLog::entries());
    }

    /**
     * 数据没有变化时不触发 updating / updated
     * @return void
     */
    public function testNoUpdatingEventsWhenNothingChanged(): void
    {
        $model = $this->newModel();
        $this->assertTrue($model->save());

        EventLog::reset();
        EventUserModel::observe(new EventObserver('o1'));

        $this->assertTrue($model->save());

        $this->assertSame([
            'o1:saving',
            'model:onSaving',
            'o1:saved',
            'model:onSaved',
        ], EventLog::entries());
    }

    /**
     * 事件回调内可获取本次改动与创建状态
     * @return void
     */
    public function testChangesAndCreatedStateInsideEvents(): void
    {
        $observer = new InspectObserver('o1');
        EventUserModel::observe($observer);

        $model = $this->newModel();
        $this->assertTrue($model->save());

        $this->assertFalse($observer->captured['creating_created']);
        $this->assertTrue($observer->captured['created_created']);
        $this->assertArrayHasKey('username', $observer->captured['created']);

        $this->assertTrue($model->save(['integral' => 6]));

        $this->assertSame(['integral' => 6], $observer->captured['updated']);
        $this->assertSame(['integral' => 6], $model->getChanges());
        $this->assertTrue($model->wasChanged(['integral']));
        $this->assertFalse($model->wasRecentlyCreated());
    }

    /**
     * saving / updating 事件里修改的属性应写入数据库
     * @return void
     */
    public function testHookMutationsArePersisted(): void
    {
        $model = $this->newModel(['integral' => 1]);
        $this->assertTrue($model->save());

        EventUserModel::observe(new MutateObserver());

        $this->assertTrue($model->save(['username' => $this->newUsername()]));

        $fresh = $model->fresh();
        $this->assertSame(11, (int)$fresh->getDataValue('integral'));
        $this->assertSame(3.5, (float)$fresh->getDataValue('balance'));
    }

    /**
     * 已解析观察者后新增的观察者立即生效
     * @return void
     */
    public function testObserverAddedAfterResolveTakesEffect(): void
    {
        $first = new EventObserver('o1');
        EventUserModel::observe($first);

        $model = $this->newModel();
        $this->assertTrue($model->save());
        $this->assertSame(['saving', 'creating', 'created', 'saved'], $first->events);

        EventLog::reset();
        $second = new EventObserver('o2');
        EventUserModel::observe($second);

        $this->assertTrue($model->save(['integral' => 8]));

        $this->assertContains('o1:saving', EventLog::entries());
        $this->assertContains('o2:saving', EventLog::entries());
    }

    /**
     * 保存失败时不应刷新原始数据，未保存的改动仍然可重试
     * @return void
     */
    public function testFailedSaveKeepsDirtyState(): void
    {
        $model = $this->newModel(['integral' => 1]);
        $this->assertTrue($model->save());

        $observer = new EventObserver('o1', 'updating');
        EventUserModel::observe($observer);

        $model->setAttribute('integral', 20);
        $this->assertTrue($model->isDirty(['integral']));
        $this->assertFalse($model->save());

        $this->assertTrue($model->isDirty(['integral']));
        $this->assertSame(1, (int)$model->fresh()->getDataValue('integral'));

        EventUserModel::clearObservers();
        $this->assertTrue($model->save());
        $this->assertSame(20, (int)$model->fresh()->getDataValue('integral'));
        $this->assertFalse($model->isDirty());
    }

    /**
     * @return void
     */
    public function testFireEventUnknownEventReturnsTrue(): void
    {
        $this->assertTrue($this->newModel()->fireEvent('not_exists_event'));
    }
}
