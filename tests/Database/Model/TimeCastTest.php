<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use DateTime;
use Larmias\Database\Model;
use Larmias\Support\Reflection\ClassInvoker;
use Larmias\Support\Time\Date;
use Larmias\Support\Time\Moment;
use LarmiasTest\Database\TestCase;

use function json_encode;

/**
 * 时间字段测试模型
 */
class TimeFieldModel extends Model
{
    /**
     * @var string|null
     */
    protected ?string $table = 't_time';

    /**
     * @var bool
     */
    protected bool $autoWriteTimestamp = false;

    /**
     * @var array
     */
    protected array $cast = [
        'birthday' => 'date',
        'expire_at' => 'datetime:Y/m/d',
        'sort' => 'int',
    ];

    public function initialize(): void
    {
        $this->schema([
            'id' => 'int',
            'create_time' => 'datetime',
            'update_time' => 'datetime',
            'birthday' => 'date',
            'expire_at' => 'string',
            'timestamp_at' => 'timestamp',
            'amount' => 'float',
            'deleted' => 'bool',
            'remark' => 'string',
            'sort' => 'int',
        ]);
    }
}

class TimeCastTest extends TestCase
{
    /**
     * Model::maker 会读取真实表结构，测试前先建表
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $query = $this->newQuery();
        $query->execute('DROP TABLE IF EXISTS t_time');
        $query->execute('CREATE TABLE `t_time` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `create_time` datetime DEFAULT NULL,
            `update_time` datetime DEFAULT NULL,
            `birthday` date DEFAULT NULL,
            `expire_at` varchar(50) DEFAULT NULL,
            `timestamp_at` timestamp NULL DEFAULT NULL,
            `amount` decimal(10,2) NOT NULL DEFAULT 0,
            `deleted` tinyint(1) NOT NULL DEFAULT 0,
            `remark` varchar(255) DEFAULT NULL,
            `sort` int(11) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        try {
            $this->newQuery()->execute('DROP TABLE IF EXISTS t_time');
        } catch (\Throwable) {
        }

        parent::tearDown();
    }

    public function testSchemaDatetimeAutoCast(): void
    {
        $model = TimeFieldModel::make(['create_time' => '2024-01-02 03:04:05']);

        $this->assertTrue($model->isTimeField('create_time'));
        $this->assertInstanceOf(Moment::class, $model->create_time);
        $this->assertSame('2024-01-02 03:04:05', $model->create_time->format());
        $this->assertSame('2024-01-02 03:04:05', $model->toArray()['create_time']);
    }

    public function testDateCastKeepsDateOnly(): void
    {
        $model = TimeFieldModel::make(['birthday' => '2024-01-02']);

        $this->assertInstanceOf(Moment::class, $model->birthday);
        $this->assertSame('2024-01-02', $model->birthday->format());

        $model->birthday = '2024-03-04 05:06:07';

        $this->assertSame('2024-03-04', $model->getDataValue('birthday'));
        $this->assertSame('2024-03-04', $model->toArray()['birthday']);
    }

    public function testCustomFormatAffectsOutput(): void
    {
        $model = TimeFieldModel::make(['expire_at' => '2024-01-02 03:04:05']);

        $this->assertInstanceOf(Moment::class, $model->expire_at);
        $this->assertSame('2024/01/02', $model->expire_at->format());
        $this->assertSame('2024/01/02', $model->toArray()['expire_at']);
        $this->assertSame('{"expire_at":"2024\/01\/02"}', (string)$model);
    }

    public function testTimestampCastToObject(): void
    {
        $model = TimeFieldModel::make(['timestamp_at' => '2024-01-02 03:04:05']);

        $this->assertInstanceOf(Moment::class, $model->timestamp_at);

        $model->timestamp_at = '2024-05-06 07:08:09';

        $this->assertSame('2024-05-06 07:08:09', $model->getDataValue('timestamp_at'));
    }

    public function testNamePatternFallback(): void
    {
        $model = TimeFieldModel::make([]);
        $model->setAttribute('deleted_at', '2024-01-02 03:04:05');

        $this->assertTrue($model->isTimeField('deleted_at'));
        $this->assertInstanceOf(Moment::class, $model->deleted_at);

        $model->setAttribute('publish_time', '2024-01-02 03:04:05');
        $this->assertInstanceOf(Moment::class, $model->publish_time);
    }

    public function testExplicitNonTimeCastWins(): void
    {
        $model = TimeFieldModel::make(['sort' => '12']);

        $this->assertFalse($model->isTimeField('sort'));
        $this->assertSame(12, $model->sort);
    }

    public function testSchemaTypeWinsOverNamePattern(): void
    {
        $model = TimeFieldModel::make(['deleted' => 1]);

        $this->assertFalse($model->isTimeField('deleted'));
        $this->assertTrue($model->deleted);
    }

    public function testPlainStringFieldIsNotTime(): void
    {
        $model = TimeFieldModel::make(['remark' => 'hello']);

        $this->assertFalse($model->isTimeField('remark'));
        $this->assertSame('hello', $model->remark);
    }

    public function testExplicitTimeFields(): void
    {
        $model = TimeFieldModel::make(['remark' => '2024-01-02 03:04:05'])->timeFields(['remark']);

        $this->assertTrue($model->isTimeField('remark'));
        $this->assertInstanceOf(Moment::class, $model->remark);
    }

    public function testCustomTimeClass(): void
    {
        $model = TimeFieldModel::make(['create_time' => '2024-01-02 03:04:05']);
        $invoker = ClassInvoker::make($model);
        $invoker->setProperty('timeClass', Date::class);

        $this->assertInstanceOf(Date::class, $model->create_time);
    }

    public function testDisableObjectCast(): void
    {
        $model = TimeFieldModel::make(['create_time' => '2024-01-02 03:04:05'])->timeObjectCast(false);

        $this->assertSame('2024-01-02 03:04:05', $model->create_time);
        $this->assertSame('2024-01-02 03:04:05', $model->toArray()['create_time']);
    }

    public function testWriteTimeObjectToScalar(): void
    {
        $model = TimeFieldModel::make([]);
        $moment = Moment::from('2024-02-03 04:05:06');
        $model->create_time = $moment;

        $this->assertSame('2024-02-03 04:05:06', $model->getDataValue('create_time'));
        $this->assertInstanceOf(Moment::class, $model->create_time);
        $this->assertNotSame($moment, $model->create_time);
    }

    public function testWriteNativeDateTime(): void
    {
        $model = TimeFieldModel::make([]);
        $model->update_time = new DateTime('2024-06-07 08:09:10');

        $this->assertSame('2024-06-07 08:09:10', $model->getDataValue('update_time'));
    }

    public function testWriteStringAndTimestamp(): void
    {
        $model = TimeFieldModel::make([]);

        $model->create_time = '2024-01-02 03:04:05';
        $this->assertSame('2024-01-02 03:04:05', $model->getDataValue('create_time'));

        $model->update_time = 1704164645;
        $this->assertSame(
            Moment::from(1704164645)->toDateTimeString(),
            $model->getDataValue('update_time')
        );
    }

    public function testChangedDataNotDirtyWithEquivalentObject(): void
    {
        $model = TimeFieldModel::make(['create_time' => '2024-01-02 03:04:05']);
        $model->create_time = Moment::from('2024-01-02 03:04:05');

        $invoker = ClassInvoker::make($model);

        $this->assertSame([], $invoker->getChangedData());
    }

    public function testCheckDataWriteCast(): void
    {
        $model = TimeFieldModel::make(['create_time' => Moment::from('2024-01-02 03:04:05')]);
        $data = $model->getData();

        $model->checkDataWrite($data);

        $this->assertSame('2024-01-02 03:04:05', $data['create_time']);
    }

    public function testAutoWriteTimestamp(): void
    {
        $model = TimeFieldModel::make([]);
        $invoker = ClassInvoker::make($model);
        $invoker->setProperty('autoWriteTimestamp', true);

        $data = [];
        $model->checkDataWrite($data);

        $this->assertArrayHasKey('create_time', $data);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data['create_time']);
    }

    public function testJsonEncodeModel(): void
    {
        $model = TimeFieldModel::make(['create_time' => '2024-01-02 03:04:05', 'remark' => 'ok']);

        $this->assertSame(
            '{"create_time":"2024-01-02 03:04:05","remark":"ok"}',
            json_encode($model->toArray(), JSON_UNESCAPED_UNICODE)
        );
    }
}
