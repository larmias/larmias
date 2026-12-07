<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use LarmiasTest\Database\Model\UserInfoModel;
use LarmiasTest\Database\Model\UserModel;

class ModelRelationTest extends TestCase
{
    /**
     * @return void
     */
    public function testUserInfoSave(): void
    {
        $model = UserModel::first();
        $model->userInfo()->save([
            'age' => mt_rand(22, 35),
            'address' => date('YmdHis'),
        ]);
        $this->assertSame($model->id, $model->userInfo->user_id);
    }

    /**
     * @return void
     */
    public function testUserInfoGet(): void
    {
        $model = UserModel::first();
        $this->assertSame($model->id, $model->userInfo->user_id);
        $userInfo = $model->userInfo()->field('id,user_id,address')->where('user_id', $model->id)->first();
        $this->assertSame($model->id, $userInfo->user_id);
        $address = date('YmdHis');
        $userInfo->save(['address' => $address]);
        $this->assertSame($address, $userInfo->address);
    }

    /**
     * @return void
     */
    public function testUserInfoUpdate(): void
    {
        $model = UserModel::first();
        $age = mt_rand(22, 35);
        $model->userInfo->save(['age' => $age]);
        $this->assertSame($age, $model->userInfo->age);
    }

    /**
     * @return void
     */
    public function testHasOneWith(): void
    {
        $list = UserModel::with(['userInfo' => function ($query) {
            $query->field('id,user_id');
        }])->get();
        $this->assertSame($list[0]->id, $list[0]->userInfo->user_id);

        $data = UserModel::with(['userInfo' => function ($query) {
            $query->field('id,user_id');
        }])->first();
        $this->assertSame($data->id, $data->userInfo->user_id);
    }

    public function testPaginateWith(): void
    {
        $userList = UserModel::with('userInfo')
            ->where('id', 1)
            ->paginate();
        $this->assertTrue(!$userList->isEmpty());
    }

    public function testAttrUpdateWith(): void
    {
        $userList = UserModel::with('userInfo')
            ->where('id', 1)->paginate();
        foreach ($userList as $item) {
            $item->userInfo['age'] = 25;
        }
        dump($userList->toArray());
        $this->assertTrue(true);
    }

    /**
     * @return void
     */
    public function testBelongsToWith(): void
    {
        $list = UserInfoModel::make()->with(['user' => function ($query) {
            $query->field('id');
        }])->get();

        $this->assertSame($list[0]->user_id, $list[0]->user->id);

        $data = UserInfoModel::make()->with(['user' => function ($model) {
            $model->field('id');
        }])->first();
        $this->assertSame($data->user_id, $data->user->id);
    }

    /**
     * @return void
     */
    public function testHasManyWith(): void
    {
        $list = UserModel::with(['messages' => function ($model) {
            $model->field('id,user_id');
        }])->get();
        $this->assertSame($list[0]->id, $list[0]->messages[0]->user_id);

        $data = UserModel::with(['messages' => function ($model) {
            $model->field('id,user_id');
        }])->first();
        $this->assertSame($data->id, $data->messages[0]->user_id);
    }

    /**
     * @return void
     */
    public function testBelongsToManySave(): void
    {
        $user = UserModel::find(1);
        $pivotList = $user->roles()->save([1, 2, 3]);
        $this->assertNotEmpty($pivotList);
        $this->assertSame($user->id, $pivotList[0]->user_id);
    }

    /**
     * @return void
     */
    public function testBelongsToManyGet(): void
    {
        $user = UserModel::find(1);
        dump($user->roles[0]->toArray());
        $this->assertTrue($user->roles->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testBelongsToManyWith(): void
    {
        $userList = UserModel::with(['roles'])->where('id', 1)->get();
        $this->assertTrue($userList[0]->roles->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testBelongsToManyDel(): void
    {
        $user = UserModel::find(1);
        $count = $user->roles()->detach();
        $this->assertTrue($count > 0);
    }
}