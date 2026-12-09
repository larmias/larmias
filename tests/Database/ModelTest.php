<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use InvalidArgumentException;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use LarmiasTest\Database\Model\RoleModel;
use LarmiasTest\Database\Model\UserInfoModel;
use LarmiasTest\Database\Model\UserModel;
use LarmiasTest\Database\Model\UserScopeModel;
use LarmiasTest\Database\Model\UserSoftDelModel;

class ModelTest extends TestCase
{
    /**
     * @return void
     */
    public function testInsert(): void
    {
        $username = 'test' . mt_rand(100, 999);
        $result = UserModel::insert([
            'username' => $username,
            'password' => '123456'
        ]);

        $this->assertTrue($result > 0);

        $username = 'test' . mt_rand(100, 999);
        $result = UserModel::insertGetId([
            'username' => $username,
            'password' => '123456'
        ]);

        $this->assertNotEmpty($result);

        $result = UserModel::insertAll([
            ['username' => 'test' . mt_rand(100, 999), 'password' => '123456'],
            ['username' => 'test' . mt_rand(100, 999), 'password' => '123456'],
            ['username' => 'test' . mt_rand(100, 999), 'password' => '123456'],
        ]);

        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testUpdate(): void
    {
        $username = 'test' . mt_rand(100, 999);
        $result = UserModel::where('id', 1)->update([
            'username' => $username,
            'password' => '123456'
        ]);

        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testCreate(): void
    {
        $username = 'test' . mt_rand(100, 999);
        $model = UserModel::create([
            'username' => $username,
            'password' => '123456',
            'info' => ['friend_id' => 100, 'address' => ['name' => 'test name', 'address' => 'test address']],
        ]);

        $this->assertSame($model->username, $username);
    }

    /**
     * @return void
     */
    public function testFind(): void
    {
        $model = UserModel::find(1);
        $this->assertNotEmpty($model);
        $this->assertSame($model->id, 1);
        $this->assertNotSame(0, $model->integral);
    }

    /**
     * @return void
     */
    public function testGet(): void
    {
        $userList = UserModel::get();
        $userList->where('id', 1)->each(function ($item) {
            dump($item->toArray());
        });
        $this->assertTrue($userList->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testChunk()
    {
        UserModel::where('status', 1)->chunk(1, function ($userList) {
            foreach ($userList as $item) {
                dump($item->toArray());
            }
        });
        $this->assertTrue(true);
    }

    /**
     * @return void
     */
    public function testSave(): void
    {
        $username = 'test' . mt_rand(100, 999);
        $model = UserModel::make();
        $this->assertFalse($model->isExists());
        $this->assertTrue($model->save([
            'username' => $username,
            'password' => '123456',
            'status' => 1,
        ]));
        $this->assertTrue($model->isExists());
        $this->assertSame($model->username, $username);
        $this->assertSame(-1, $model->integral);
        $model->save([
            'integral' => 1,
            'status' => 1,
        ]);
        $this->assertSame(1, $model->integral);
    }

    /**
     * @return void
     */
    public function testDelete(): void
    {
        $model = UserModel::orderBy('id', 'DESC')->firstOrFail();
        $this->assertTrue($model->delete());
        $this->assertFalse($model->isExists());
    }

    /**
     * @return void
     */
    public function testGenUniqueId(): void
    {
        $id = UserSoftDelModel::make()->generateUniqueId();
        dump($id);
        $this->assertNotEmpty($id);
    }

    /**
     * @return void
     */
    public function testSoftDelete(): void
    {
        $model = UserSoftDelModel::where('id', '>', 0)->orderBy('id', 'DESC')->first();
        $this->assertTrue($model->isExists());
        $model->delete();
        $this->assertFalse($model->isExists());
    }

    /**
     * @return void
     */
    public function testHiddenAndGuard(): void
    {
        $model = UserSoftDelModel::create([
            'username' => mt_rand(111111, 666666),
            'password' => '123456',
            'status' => 0,
        ]);

        dump($model->toArray());

        $this->assertNotEquals(0, UserSoftDelModel::find($model->id)->status);
    }

    /**
     * @return void
     */
    public function testIncrAndDecr(): void
    {
        $model = UserModel::find($this->getLastUserId());
        $this->assertTrue($model->incr('integral', 1)->update() > 0);
        $this->assertTrue($model->decr('integral', 1)->update() > 0);
    }

    /**
     * @return void
     */
    public function testScope(): void
    {
        $user = UserScopeModel::scope('username', 'test')->first();
        $this->assertSame($user->username, 'test');
    }

    /**
     * @return void
     */
    public function testCounterPreservesUnrelatedEdits(): void
    {
        $user = UserModel::create(['username' => 'counter', 'password' => 'test']);
        $user->username = 'pending';
        $user->increment('integral');
        $user->decrement('integral');
        self::assertTrue($user->isDirty(['username']));
        self::assertTrue($user->save());
        self::assertSame('pending', $user->fresh()->username);
    }

    public function testExplicitKeyOnNewInstance(): void
    {
        $id = $this->getLastUserId() + 10;
        $attributes = ['id' => $id];
        $values = ['username' => 'explicit', 'password' => 'test'];
        self::assertFalse(UserModel::firstOrNew($attributes, $values)->exists());
        self::assertTrue(UserModel::firstOrCreate($attributes, $values)->wasRecentlyCreated());
        self::assertSame('explicit', UserModel::findOrFail($id)->username);
        self::assertTrue(UserModel::updateOrCreate(['id' => $id + 1], $values)->wasRecentlyCreated());
    }

    public function testScopeNotExists(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('scope not exists: not_exists');

        UserScopeModel::scope('not_exists')->get();
    }

    /**
     * @return void
     */
    public function testWasRecentlyCreatedAndChanges(): void
    {
        $model = UserModel::make()->fill([
            'username' => 'changes_' . mt_rand(100000, 999999),
            'password' => '123456',
        ]);
        $model->save();

        $this->assertTrue($model->wasRecentlyCreated());
        $this->assertTrue($model->exists());
        $this->assertSame([], $model->getDirty());
        $this->assertTrue($model->isClean());

        $model->save(['integral' => 7]);

        $this->assertFalse($model->wasRecentlyCreated());
        $this->assertSame(['integral' => 7], $model->getChanges());
        $this->assertTrue($model->wasChanged(['integral']));
        $this->assertFalse($model->wasChanged(['username']));
        $this->assertTrue($model->isClean());
    }

    /**
     * @return void
     */
    public function testIsDirty(): void
    {
        $model = UserModel::orderBy('id')->firstOrFail();

        $this->assertFalse($model->isDirty());
        $model->setAttribute('username', 'dirty_' . mt_rand(100000, 999999));

        $this->assertTrue($model->isDirty());
        $this->assertTrue($model->isDirty(['username']));
        $this->assertFalse($model->isDirty(['password']));
        $this->assertFalse($model->isClean());
    }

    /**
     * @return void
     */
    public function testSetExists(): void
    {
        $model = UserModel::make();

        $this->assertFalse($model->exists());
        $model->setExists(true);
        $this->assertTrue($model->exists());
        $this->assertTrue($model->isExists());
    }

    /**
     * @return void
     */
    public function testGuardedAndHiddenFields(): void
    {
        $model = UserSoftDelModel::create([
            'username' => 'guard_' . mt_rand(100000, 999999),
            'password' => '123456',
            'status' => 0,
        ]);

        $this->assertSame(0, $model->getDataValue('status'));
        $this->assertNotSame(0, UserSoftDelModel::find($model->id)->getDataValue('status'));
        $this->assertArrayNotHasKey('password', $model->toArray());
    }

    /**
     * @return void
     */
    public function testFirstOrCreate(): void
    {
        $username = 'foc_' . mt_rand(100000, 999999);

        $created = UserModel::firstOrCreate(['username' => $username], ['password' => '123456']);
        $this->assertSame($username, $created->username);
        $this->assertTrue($created->wasRecentlyCreated());

        $existing = UserModel::firstOrCreate(['username' => $username], ['password' => '654321']);
        $this->assertSame($created->id, $existing->id);
        $this->assertFalse($existing->wasRecentlyCreated());
    }

    /**
     * @return void
     */
    public function testFirstOrNew(): void
    {
        $username = 'fon_' . mt_rand(100000, 999999);
        $model = UserModel::firstOrNew(['username' => $username], ['password' => '123456']);

        $this->assertSame($username, $model->username);
        $this->assertFalse($model->exists());
    }

    /**
     * @return void
     */
    public function testUpdateOrCreate(): void
    {
        $username = 'uoc_' . mt_rand(100000, 999999);

        $created = UserModel::updateOrCreate(['username' => $username], ['integral' => 3]);
        $this->assertSame(3, $created->integral);

        $updated = UserModel::updateOrCreate(['username' => $username], ['integral' => 5]);
        $this->assertSame($created->id, $updated->id);
        $this->assertSame(5, $updated->integral);
        $this->assertFalse($updated->wasRecentlyCreated());
    }

    /**
     * @return void
     */
    public function testRefreshAndFresh(): void
    {
        $model = UserModel::orderBy('id')->firstOrFail();
        $origin = $model->username;

        $model->setAttribute('username', 'changed_in_memory');
        $this->assertSame($origin, $model->refresh()->username);
        $this->assertSame($origin, $model->fresh()->username);
    }

    /**
     * @return void
     */
    public function testIncrementAndDecrement(): void
    {
        $model = UserModel::orderBy('id')->firstOrFail();
        $before = (int)$model->getDataValue('integral');

        $this->assertSame(1, $model->increment('integral', 2));
        $this->assertSame($before + 2, (int)$model->getDataValue('integral'));

        $this->assertSame(1, $model->decrement('integral', 1));
        $this->assertSame($before + 1, (int)$model->getDataValue('integral'));
    }

    /**
     * @return void
     */
    public function testLoadCount(): void
    {
        $model = UserModel::orderBy('id')->firstOrFail();
        $model->loadCount('messages,roles');

        $this->assertSame($model->messages()->count(), $model->messages_count);
        $this->assertSame($model->roles()->count(), $model->roles_count);
    }

    /**
     * @return void
     */
    public function testSaveQuietly(): void
    {
        $model = UserModel::make()->fill([
            'username' => 'quiet_' . mt_rand(100000, 999999),
            'password' => '123456',
        ]);

        $this->assertTrue($model->saveQuietly());
        $this->assertTrue($model->exists());
    }

    /**
     * @return void
     */
    public function testPush(): void
    {
        $model = UserModel::make()->fill([
            'username' => 'push_' . mt_rand(100000, 999999),
            'password' => '123456',
        ]);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18, 'address' => 'push']));

        $this->assertTrue($model->push());
        $this->assertTrue($model->exists());
        $this->assertTrue($model->userInfo->exists());
    }

    /**
     * @return void
     */
    public function testGetTable(): void
    {
        $this->assertSame('t_user', UserModel::make()->getTable());
        $this->assertSame('t_role', RoleModel::make()->getTable());
    }

    /**
     * 查询方法基于克隆实现，不应污染原查询
     * @return void
     */
    public function testQueryDoesNotLeakOptions(): void
    {
        $query = UserModel::where('id', 1);
        $query->first();

        $this->assertNull($query->getOptions()['limit']);
        $this->assertSame([], $query->getOptions()['field']);
        $this->assertCount(1, $query->getOptions()['where']);
    }

    /**
     * @return void
     */
    public function testQueryUpdateResetsWriteState(): void
    {
        $query = UserModel::where('id', 1)->incr('integral', 1);
        $this->assertSame(1, $query->update(['username' => 'reset_' . mt_rand(100000, 999999)]));

        $this->assertSame([], $query->getOptions()['incr']);
        $this->assertSame([], $query->getOptions()['data']);
    }

    /**
     * @return void
     */
    public function testFindOrFailMessage(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('table=t_user, id=999999 not found');

        UserModel::findOrFail(999999);
    }

    /**
     * @return void
     */
    public function testFirstOrFailMessage(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('table=t_user');

        UserModel::where('id', 999999)->firstOrFail();
    }
}
