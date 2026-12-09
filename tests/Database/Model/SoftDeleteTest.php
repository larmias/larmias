<?php

declare(strict_types=1);

namespace Model;

use Larmias\Database\Model;
use Larmias\Database\Model\Concerns\SoftDelete;
use Larmias\Support\Reflection\ClassInvoker;
use LarmiasTest\Database\Model\UserSoftDelModel;
use LarmiasTest\Database\TestCase;
use Throwable;

class SoftDeleteIntModel extends Model
{
    use SoftDelete;

    protected ?string $table = 't_soft_delete';
}

class SoftDeleteCastModel extends Model
{
    use SoftDelete;

    protected ?string $table = 't_soft_delete';

    protected array $cast = ['deleted' => 'int'];
}

class SoftDeleteTimeModel extends Model
{
    use SoftDelete;

    protected ?string $table = 't_soft_delete';

    public function initialize(): void
    {
        $this->softDeleteField = 'deleted_at';
        $this->softDeleteDefaultValue = null;
    }
}

class SoftDeleteTimestampModel extends Model
{
    use SoftDelete;

    protected ?string $table = 't_soft_delete';

    public function initialize(): void
    {
        $this->softDeleteField = 'deleted_ts';
        $this->softDeleteDefaultValue = null;
    }
}

class SoftDeleteTest extends TestCase
{
    protected const TABLE = 't_soft_delete';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $query = $this->newQuery();
        $query->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $query->execute('CREATE TABLE `' . self::TABLE . '` (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(50) NOT NULL DEFAULT \'\',
            `deleted` int(11) NOT NULL DEFAULT 0,
            `deleted_at` datetime DEFAULT NULL,
            `deleted_ts` timestamp NULL DEFAULT NULL,
            `create_time` datetime DEFAULT NULL,
            `update_time` datetime DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->table(self::TABLE)->insertAll([
            ['name' => 'a'],
            ['name' => 'b'],
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        try {
            $this->newQuery()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    /**
     * @return void
     */
    public function testDelete(): void
    {
        $model = UserSoftDelModel::first();
        $this->assertFalse($model->trashed());
        $model->delete();
        $this->assertTrue($model->trashed());
    }

    /**
     * @return void
     */
    public function testRestore(): void
    {
        /** @var UserSoftDelModel $model */
        $model = UserSoftDelModel::onlyTrashed()->first();
        $this->assertTrue($model->trashed());
        $this->assertTrue($model->restore());
        $this->assertFalse($model->trashed());
    }

    /**
     * @return void
     */
    public function testForceDelete(): void
    {
        /** @var UserSoftDelModel $model */
        $model = UserSoftDelModel::orderByRaw('id DESC')->first();
        $this->assertTrue($model->forceDelete(true)->delete());
    }

    /**
     * @return void
     */
    public function testDefaultQueryExcludesTrashed(): void
    {
        $model = SoftDeleteIntModel::first();
        $this->assertTrue($model->delete());

        $this->assertSame(1, SoftDeleteIntModel::count());
        $this->assertSame(2, SoftDeleteIntModel::withTrashed()->count());
        $this->assertSame(1, SoftDeleteIntModel::onlyTrashed()->count());
    }

    /**
     * @return void
     */
    public function testOnlyTrashedReturnsTrashedModel(): void
    {
        SoftDeleteIntModel::first()->delete();

        /** @var SoftDeleteIntModel $model */
        $model = SoftDeleteIntModel::onlyTrashed()->first();

        $this->assertTrue($model->trashed());
        $this->assertTrue($model->isExists());
    }

    /**
     * @return void
     */
    public function testQueryWithTrashedAndOnlyTrashed(): void
    {
        $model = SoftDeleteIntModel::first();
        $model->delete();

        $this->assertSame(2, $model->queryWithTrashed()->count());
        $this->assertSame(1, $model->queryOnlyTrashed()->count());
    }

    /**
     * @return void
     */
    public function testDeleteSetsModelNotExists(): void
    {
        $model = SoftDeleteIntModel::first();

        $this->assertTrue($model->delete());
        $this->assertFalse($model->isExists());
        $this->assertTrue($model->trashed());
    }

    /**
     * @return void
     */
    public function testDeleteReturnsFalseWhenAlreadyTrashed(): void
    {
        $model = SoftDeleteIntModel::first();
        $this->assertTrue($model->delete());

        $this->assertFalse($model->delete());
    }

    /**
     * @return void
     */
    public function testDeleteReturnsFalseWhenModelNotExists(): void
    {
        $this->assertFalse(SoftDeleteIntModel::make()->delete());
    }

    /**
     * @return void
     */
    public function testRestoreSetsModelExists(): void
    {
        SoftDeleteIntModel::first()->delete();

        /** @var SoftDeleteIntModel $model */
        $model = SoftDeleteIntModel::onlyTrashed()->first();

        $this->assertTrue($model->restore());
        $this->assertFalse($model->trashed());
        $this->assertTrue($model->isExists());
        $this->assertSame(2, SoftDeleteIntModel::count());
    }

    /**
     * @return void
     */
    public function testRestoreReturnsFalseWhenNotTrashed(): void
    {
        $this->assertFalse(SoftDeleteIntModel::first()->restore());
    }

    /**
     * @return void
     */
    public function testForceDeleteRemovesRow(): void
    {
        $model = SoftDeleteIntModel::first();

        $this->assertFalse($model->isForceDelete());
        $this->assertTrue($model->forceDelete(true)->isForceDelete());
        $this->assertTrue($model->delete());
        $this->assertFalse($model->isExists());

        $this->assertSame(1, SoftDeleteIntModel::count());
        $this->assertSame(1, SoftDeleteIntModel::withTrashed()->count());
        $this->assertSame(0, SoftDeleteIntModel::onlyTrashed()->count());
    }

    /**
     * @return void
     */
    public function testForceDeleteCanBeDisabled(): void
    {
        $model = SoftDeleteIntModel::first();

        $this->assertFalse($model->forceDelete(false)->isForceDelete());
    }

    /**
     * @return void
     */
    public function testTrashedWithNullDefaultValue(): void
    {
        $model = SoftDeleteTimeModel::first();

        $this->assertFalse($model->trashed());
        $this->assertTrue($model->delete());
        $this->assertTrue($model->trashed());
    }

    /**
     * @return void
     */
    public function testGetSoftDeleteFieldType(): void
    {
        $this->assertSame('integer', ClassInvoker::make(SoftDeleteIntModel::make())->getSoftDeleteFieldType());
        $this->assertSame('int', ClassInvoker::make(SoftDeleteCastModel::make())->getSoftDeleteFieldType());
        $this->assertSame('datetime', ClassInvoker::make(SoftDeleteTimeModel::make())->getSoftDeleteFieldType());
        $this->assertSame('timestamp', ClassInvoker::make(SoftDeleteTimestampModel::make())->getSoftDeleteFieldType());
    }

    /**
     * @return void
     */
    public function testGetSoftDeleteValue(): void
    {
        $this->assertSame(1, ClassInvoker::make(SoftDeleteIntModel::make())->getSoftDeleteValue());
        $this->assertSame(1, ClassInvoker::make(SoftDeleteCastModel::make())->getSoftDeleteValue());

        $datetime = ClassInvoker::make(SoftDeleteTimeModel::make())->getSoftDeleteValue();
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $datetime);

        $timestamp = ClassInvoker::make(SoftDeleteTimestampModel::make())->getSoftDeleteValue();
        $this->assertIsInt($timestamp);
    }

    /**
     * @return void
     */
    public function testSoftDeleteWritesTimeValue(): void
    {
        $model = SoftDeleteTimeModel::first();
        $this->assertTrue($model->delete());

        $row = $this->newQuery()->table(self::TABLE)->where('id', $model->id)->first();

        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $row['deleted_at']);
        $this->assertSame(1, SoftDeleteTimeModel::count());
        $this->assertSame(1, SoftDeleteTimeModel::onlyTrashed()->count());
    }

    /**
     * @return void
     */
    public function testSoftDeleteWritesTimestampValue(): void
    {
        $model = SoftDeleteTimestampModel::first();
        $this->assertTrue($model->delete());

        $row = $this->newQuery()->table(self::TABLE)->where('id', $model->id)->first();

        $this->assertNotNull($row['deleted_ts']);
        $this->assertSame(1, SoftDeleteTimestampModel::onlyTrashed()->count());
    }
}
