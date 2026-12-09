<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Model;

use InvalidArgumentException;
use Larmias\Database\Model;
use Larmias\Database\Model\Collection;
use Larmias\Database\Model\Relations\HasMany;
use Larmias\Database\Model\Relations\HasOne;
use Larmias\Stringable\Str;
use Larmias\Support\Time\Moment;
use LarmiasTest\Database\TestCase;

use function json_encode;

/**
 * 属性输出/序列化测试模型
 */
class ConvUserModel extends Model
{
    /**
     * @var string|null
     */
    protected ?string $table = 't_user';

    /**
     * @var array
     */
    protected array $cast = [
        'integral' => 'int',
        'info' => 'array',
    ];

    /**
     * 初始化
     * @return void
     */
    public function initialize(): void
    {
        $this->schema([
            'id' => 'int',
            'username' => 'string',
            'password' => 'string',
            'integral' => 'int',
            'status' => 'int',
            'info' => 'json',
            'create_time' => 'datetime',
            'update_time' => 'datetime',
        ]);
    }

    /**
     * 访问器：昵称由用户名派生
     * @param mixed $value
     * @return string
     */
    public function getNicknameAttr(mixed $value): string
    {
        return 'nick_' . $this->getDataValue('username');
    }

    /**
     * 访问器：返回时间对象，用于验证输出归一化
     * @param mixed $value
     * @return Moment
     */
    public function getBirthdayTextAttr(mixed $value): Moment
    {
        return Moment::from('2000-01-02 03:04:05');
    }

    /**
     * @return HasOne
     */
    public function userInfo(): HasOne
    {
        return $this->hasOne(UserInfoModel::class, 'user_id', 'id');
    }

    /**
     * @return HasMany
     */
    public function messages(): HasMany
    {
        return $this->hasMany(UserMessageModel::class, 'user_id', 'id');
    }
}

class ConversionTest extends TestCase
{
    /**
     * @param array $data
     * @return ConvUserModel
     */
    protected function makeModel(array $data = []): ConvUserModel
    {
        return ConvUserModel::make($data);
    }

    /**
     * @return void
     */
    public function testToArrayReturnsDataWithCast(): void
    {
        $model = $this->makeModel([
            'username' => 'alice',
            'password' => '123456',
            'integral' => '7',
            'info' => ['a' => 1],
        ]);

        $result = $model->toArray();

        $this->assertSame('alice', $result['username']);
        $this->assertSame('123456', $result['password']);
        $this->assertSame(7, $result['integral']);
        $this->assertSame(['a' => 1], $result['info']);
        $this->assertArrayNotHasKey('nickname', $result);
    }

    /**
     * @return void
     */
    public function testEmptyModelToArray(): void
    {
        $this->assertSame([], $this->makeModel()->toArray());
    }

    /**
     * @return void
     */
    public function testHiddenAttributeExcluded(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456']);

        $result = $model->hidden(['password'])->toArray();

        $this->assertArrayHasKey('username', $result);
        $this->assertArrayNotHasKey('password', $result);
        $this->assertTrue($model->isHidden('password'));
        $this->assertFalse($model->isHidden('username'));
    }

    /**
     * @return void
     */
    public function testHiddenMerge(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456', 'status' => 1]);

        $result = $model->hidden(['password'])->hidden(['status'], true)->toArray();

        $this->assertArrayNotHasKey('password', $result);
        $this->assertArrayNotHasKey('status', $result);
        $this->assertTrue($model->isHidden('password'));
        $this->assertTrue($model->isHidden('status'));
    }

    /**
     * @return void
     */
    public function testHiddenResetWithoutArguments(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456']);

        $model->hidden(['password']);
        $this->assertArrayNotHasKey('password', $model->toArray());

        $model->hidden();
        $this->assertArrayHasKey('password', $model->toArray());
    }

    /**
     * @return void
     */
    public function testVisibleOnlyOutputsWhitelist(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456', 'integral' => 2]);

        $result = $model->visible(['username', 'integral'])->toArray();

        $this->assertSame(['username' => 'alice', 'integral' => 2], $result);
    }

    /**
     * 显式 visible 优先于 hidden
     * @return void
     */
    public function testVisibleWinsOverHidden(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456']);

        $result = $model->visible(['password'])->hidden(['password'])->toArray();

        $this->assertSame(['password' => '123456'], $result);
    }

    /**
     * @return void
     */
    public function testIsVisibleDefault(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $this->assertTrue($model->isVisible('username'));
        $this->assertTrue($model->isVisible('not_exists'));
        $this->assertFalse($model->isHidden('username'));
    }

    /**
     * @return void
     */
    public function testAppendAccessor(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $result = $model->append(['nickname'])->toArray();

        $this->assertSame('nick_alice', $result['nickname']);
    }

    /**
     * @return void
     */
    public function testAppendMerge(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $model->append(['nickname'])->append(['birthday_text'], true);
        $result = $model->toArray();

        $this->assertSame('nick_alice', $result['nickname']);
        $this->assertSame('2000-01-02 03:04:05', $result['birthday_text']);
    }

    /**
     * 追加的访问器返回可转换对象时输出标量
     * @return void
     */
    public function testAppendCastableAccessorIsNormalized(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $result = $model->append(['birthday_text'])->toArray();

        $this->assertSame('2000-01-02 03:04:05', $result['birthday_text']);
    }

    /**
     * 追加已加载关联时输出数组
     * @return void
     */
    public function testAppendRelationIsConverted(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18, 'address' => 'earth']));

        $result = $model->append(['userInfo'])->toArray();

        $this->assertSame(['age' => 18, 'address' => 'earth'], $result['userInfo']);
    }

    /**
     * @return void
     */
    public function testAppendMissingAttributeThrows(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('property not exists:' . ConvUserModel::class . '->not_exists');

        $model->append(['not_exists'])->toArray();
    }

    /**
     * @return void
     */
    public function testMappingInputAlias(): void
    {
        $model = $this->makeModel(['username' => 'alice'])->mapping(['nick' => 'username']);

        $this->assertSame('alice', $model->nick);
    }

    /**
     * @return void
     */
    public function testConvertNameTypeSnake(): void
    {
        $model = $this->makeModel(['userName' => 'alice']);

        $result = $model->convertNameType(Str::CONVERT_SNAKE)->toArray();

        $this->assertSame(['user_name' => 'alice'], $result);
    }

    /**
     * @return void
     */
    public function testConvertNameTypeCamel(): void
    {
        $model = $this->makeModel(['user_name' => 'alice']);

        $result = $model->convertNameType(Str::CONVERT_CAMEL)->toArray();

        $this->assertSame(['userName' => 'alice'], $result);
    }

    /**
     * @return void
     */
    public function testConvertNameTypeStudly(): void
    {
        $model = $this->makeModel(['user_name' => 'alice']);

        $result = $model->convertNameType(Str::CONVERT_STUDLY)->toArray();

        $this->assertSame(['UserName' => 'alice'], $result);
    }

    /**
     * 未知类型保持原样，传入 null 关闭转换
     * @return void
     */
    public function testConvertNameTypeUnknownAndReset(): void
    {
        $model = $this->makeModel(['user_name' => 'alice']);

        $this->assertSame(['user_name' => 'alice'], $model->convertNameType(99)->toArray());
        $this->assertSame(['user_name' => 'alice'], $model->convertNameType(null)->toArray());
    }

    /**
     * 关联与追加字段同样参与命名转换
     * @return void
     */
    public function testConvertNameTypeAppliesToRelations(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18]));

        $result = $model->convertNameType(Str::CONVERT_SNAKE)->toArray();

        $this->assertSame(['age' => 18], $result['user_info']);
    }

    /**
     * @return void
     */
    public function testLoadedRelationIsOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18, 'address' => 'earth']));

        $result = $model->toArray();

        $this->assertSame(['age' => 18, 'address' => 'earth'], $result['userInfo']);
    }

    /**
     * @return void
     */
    public function testRelationCollectionIsOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $messages = new Collection([
            UserMessageModel::make(['content' => 'hello']),
            UserMessageModel::make(['content' => 'world']),
        ]);
        $model->setRelation('messages', $messages);

        $result = $model->toArray();

        $this->assertSame([['content' => 'hello'], ['content' => 'world']], $result['messages']);
    }

    /**
     * @return void
     */
    public function testNullRelationIsOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', null);

        $result = $model->toArray();

        $this->assertArrayHasKey('userInfo', $result);
        $this->assertNull($result['userInfo']);
    }

    /**
     * @return void
     */
    public function testRelationRespectsHidden(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18]));

        $result = $model->hidden(['userInfo'])->toArray();

        $this->assertArrayNotHasKey('userInfo', $result);
    }

    /**
     * @return void
     */
    public function testRelationOnlyWithVisibleWhitelist(): void
    {
        $model = $this->makeModel(['username' => 'alice']);
        $model->setRelation('userInfo', UserInfoModel::make(['age' => 18]));

        $result = $model->visible(['userInfo'])->toArray();

        $this->assertSame(['userInfo' => ['age' => 18]], $result);
    }

    /**
     * 未加载的关联不参与输出
     * @return void
     */
    public function testUnloadedRelationIsNotOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $this->assertArrayNotHasKey('userInfo', $model->toArray());
    }

    /**
     * 时间字段读取为对象，输出归一化为字符串
     * @return void
     */
    public function testTimeObjectNormalizedOnOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'create_time' => '2024-01-02 03:04:05']);

        $this->assertInstanceOf(Moment::class, $model->create_time);
        $this->assertSame('2024-01-02 03:04:05', $model->toArray()['create_time']);
    }

    /**
     * @return void
     */
    public function testToJson(): void
    {
        $model = $this->makeModel(['username' => '张三', 'integral' => 3]);

        $this->assertSame('{"username":"张三","integral":3}', $model->toJson());
        $this->assertSame('{"username":"\u5f20\u4e09","integral":3}', $model->toJson(0));
    }

    /**
     * @return void
     */
    public function testToStringEqualsToJson(): void
    {
        $model = $this->makeModel(['username' => 'alice']);

        $this->assertSame($model->toJson(), (string)$model);
    }

    /**
     * @return void
     */
    public function testJsonSerialize(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'integral' => 2]);

        $this->assertSame($model->toArray(), $model->jsonSerialize());
        $this->assertSame('{"username":"alice","integral":2}', json_encode($model, JSON_UNESCAPED_UNICODE));
    }

    /**
     * @return void
     */
    public function testHiddenAffectsJsonOutput(): void
    {
        $model = $this->makeModel(['username' => 'alice', 'password' => '123456'])->hidden(['password']);

        $this->assertSame('{"username":"alice"}', $model->toJson());
        $this->assertSame('{"username":"alice"}', json_encode($model, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 集合批量设置输出规则
     * @return void
     */
    public function testCollectionBatchOutputOptions(): void
    {
        $users = new Collection([
            ConvUserModel::make(['username' => 'a', 'password' => '1']),
            ConvUserModel::make(['username' => 'b', 'password' => '2']),
        ]);

        $users->hidden(['password'])->append(['nickname'])->convertNameType(Str::CONVERT_SNAKE);

        $this->assertSame([
            ['username' => 'a', 'nickname' => 'nick_a'],
            ['username' => 'b', 'nickname' => 'nick_b'],
        ], $users->toArray());
    }
}
