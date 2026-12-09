<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Model\Collection;
use LarmiasTest\Database\Model\UserInfoModel;
use LarmiasTest\Database\Model\UserMessageModel;
use LarmiasTest\Database\Model\UserModel;

class ModelRelationTest extends TestCase
{
    /**
     * 取一个用户，并保证其至少有一条消息（关联测试依赖关联数据存在）
     * @return UserModel
     */
    protected function userWithMessages(): UserModel
    {
        /** @var UserModel $user */
        $user = UserModel::orderBy('id')->firstOrFail();

        if ($user->messages()->count() === 0) {
            $user->messages()->save(['content' => 'relation test']);
        }

        return $user;
    }

    /**
     * 创建一个没有消息的用户（用于 doesntHave 断言）
     * @return UserModel
     */
    protected function userWithoutMessages(): UserModel
    {
        /** @var UserModel $user */
        $user = UserModel::create([
            'username' => 'no_message_' . mt_rand(100000, 999999),
            'password' => '123456',
        ]);

        return $user;
    }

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
        $user = $this->userWithMessages();

        $list = UserModel::with(['messages' => function ($model) {
            $model->field('id,user_id');
        }])->where('id', $user->id)->get();
        $this->assertSame($list[0]->id, $list[0]->messages[0]->user_id);

        $data = UserModel::with(['messages' => function ($model) {
            $model->field('id,user_id');
        }])->where('id', $user->id)->first();
        $this->assertSame($data->id, $data->messages[0]->user_id);
    }

    /**
     * @return void
     */
    public function testWithMultipleRelations(): void
    {
        $user = $this->userWithMessages();

        $data = UserModel::with('userInfo,messages')->where('id', $user->id)->first();

        $this->assertTrue($data->isRelationLoaded('userInfo'));
        $this->assertTrue($data->isRelationLoaded('messages'));
        $this->assertTrue($data->messages->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testNestedWith(): void
    {
        $user = UserModel::orderBy('id')->firstOrFail();
        $user->userInfo()->save(['age' => 20, 'address' => 'nested']);

        $data = UserModel::with('userInfo.user')->where('id', $user->id)->first();

        $this->assertNotNull($data->userInfo);
        $this->assertSame($user->id, $data->userInfo->user->id);
    }

    /**
     * @return void
     */
    public function testWithCount(): void
    {
        $user = $this->userWithMessages();

        $data = UserModel::withCount('messages')->where('id', $user->id)->first();
        $this->assertSame($user->messages()->count(), $data->messages_count);

        $data = UserModel::withCount(['messages' => 'total_messages'])->where('id', $user->id)->first();
        $this->assertSame($user->messages()->count(), $data->total_messages);

        $user->userInfo()->save(['age' => 20, 'address' => 'with count']);

        $data = UserModel::withCount('userInfo.user')->where('id', $user->id)->first();
        $this->assertSame(1, $data->user_count);

        $data = UserModel::withCount(['userInfo.user' => 'nested_total'])->where('id', $user->id)->first();
        $this->assertSame(1, $data->nested_total);
    }

    /**
     * @return void
     */
    public function testHas(): void
    {
        $user = $this->userWithMessages();

        $this->assertTrue(UserModel::has('messages')->where('id', $user->id)->exists());
        $this->assertFalse(UserModel::has('messages', '>=', 100000)->where('id', $user->id)->exists());
    }

    /**
     * @return void
     */
    public function testOrHas(): void
    {
        $user = $this->userWithMessages();

        $this->assertTrue(UserModel::where('id', -1)->orHas('messages')->where('id', $user->id)->exists());
    }

    /**
     * @return void
     */
    public function testDoesntHave(): void
    {
        $user = $this->userWithMessages();
        $lonely = $this->userWithoutMessages();

        $this->assertFalse(UserModel::doesntHave('messages')->where('id', $user->id)->exists());
        $this->assertTrue(UserModel::doesntHave('messages')->where('id', $lonely->id)->exists());

        $lonely->delete();
    }

    /**
     * @return void
     */
    public function testOrDoesntHave(): void
    {
        $lonely = $this->userWithoutMessages();

        $this->assertTrue(UserModel::where('id', $lonely->id)->orDoesntHave('messages')->where('id', -1)->exists());

        $lonely->delete();
    }

    /**
     * @return void
     */
    public function testWhereHas(): void
    {
        $user = $this->userWithMessages();

        $this->assertTrue(UserModel::whereHas('messages', function ($query) {
            $query->where('id', '>', 0);
        })->where('id', $user->id)->exists());

        $this->assertFalse(UserModel::whereHas('messages', function ($query) {
            $query->where('id', '<', 0);
        })->where('id', $user->id)->exists());
    }

    /**
     * @return void
     */
    public function testOrWhereHas(): void
    {
        $user = $this->userWithMessages();

        $this->assertTrue(UserModel::where('id', -1)->orWhereHas('messages', function ($query) {
            $query->where('id', '>', 0);
        })->where('id', $user->id)->exists());
    }

    /**
     * @return void
     */
    public function testWhereDoesntHave(): void
    {
        $user = $this->userWithMessages();

        $this->assertFalse(UserModel::whereDoesntHave('messages', function ($query) {
            $query->where('id', '>', 0);
        })->where('id', $user->id)->exists());
    }

    /**
     * @return void
     */
    public function testOrWhereDoesntHave(): void
    {
        $lonely = $this->userWithoutMessages();

        $this->assertTrue(UserModel::where('id', -1)->orWhereDoesntHave('messages')->where('id', $lonely->id)->exists());

        $lonely->delete();
    }

    /**
     * @return void
     */
    public function testLoad(): void
    {
        $user = $this->userWithMessages();

        $this->assertFalse($user->isRelationLoaded('messages'));
        $user->load('messages');
        $this->assertTrue($user->isRelationLoaded('messages'));
        $this->assertTrue($user->messages->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testLoadMissing(): void
    {
        $user = $this->userWithMessages();

        $user->loadMissing('messages');
        $first = $user->getRelation('messages');
        $user->loadMissing('messages');

        $this->assertSame($first, $user->getRelation('messages'));
    }

    /**
     * @return void
     */
    public function testRelationAccessors(): void
    {
        $user = $this->userWithMessages();
        $messages = new Collection([UserMessageModel::make(['id' => 1])]);

        $this->assertFalse($user->isRelationLoaded('custom'));
        $user->setRelation('custom', $messages);
        $this->assertTrue($user->isRelationLoaded('custom'));
        $this->assertSame($messages, $user->getRelation('custom'));
        $this->assertArrayHasKey('custom', $user->getRelations());

        $user->unsetRelation('custom');
        $this->assertFalse($user->isRelationLoaded('custom'));
        $this->assertNull($user->getRelation('custom'));
    }

    /**
     * @return void
     */
    public function testHasManySaveManyAndCreateMany(): void
    {
        $user = $this->userWithMessages();

        $saved = $user->messages()->saveMany([
            ['content' => 'save many 1'],
            ['content' => 'save many 2'],
        ]);
        $this->assertCount(2, $saved);
        $this->assertSame($user->id, $saved[0]->user_id);

        $created = $user->messages()->createMany([
            ['content' => 'create many 1'],
        ]);
        $this->assertCount(1, $created);
        $this->assertTrue($created[0]->isExists());
    }

    /**
     * @return void
     */
    public function testBelongsToAssociateAndDissociate(): void
    {
        /** @var UserInfoModel $userInfo */
        $userInfo = UserInfoModel::orderBy('id')->firstOrFail();
        $user = UserModel::orderBy('id')->firstOrFail();

        $userInfo->user()->associate($user);
        $this->assertSame($user->id, $userInfo->user_id);

        $userInfo->user()->dissociate();
        $this->assertNull($userInfo->user_id);
    }

    /**
     * @return void
     */
    public function testHasOneCreate(): void
    {
        $user = UserModel::orderBy('id')->firstOrFail();
        $userInfo = $user->userInfo()->create([
            'age' => 30,
            'address' => 'has one create',
        ]);

        $this->assertNotNull($userInfo);
        $this->assertSame($user->id, $userInfo->user_id);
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