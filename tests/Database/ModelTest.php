<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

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
}