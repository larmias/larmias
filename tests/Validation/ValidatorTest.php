<?php

declare(strict_types=1);

namespace LarmiasTest\Validation;

use Larmias\Contracts\TranslatorInterface;
use Larmias\Contracts\Validator\ValidatorException;
use Larmias\Validation\Exceptions\RuleException;
use Larmias\Validation\Validator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ValidatorTest extends TestCase
{
    /**
     * 测试基本验证功能.
     */
    public function testBasicValidation(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'age' => 25],
            ['name' => 'required|string', 'age' => 'required|integer|min:18']
        );

        $this->assertFalse($validator->fails());
        $this->assertTrue($validator->passes());
        $this->assertEmpty($validator->errors());
        $this->assertEquals(['name' => 'John', 'age' => 25], $validator->validated());
    }

    /**
     * 测试验证失败情况.
     */
    public function testValidationFails(): void
    {
        $validator = new Validator(
            ['name' => '', 'age' => 15],
            ['name' => 'required|string', 'age' => 'required|integer|min:18']
        );

        $validator->batch(true)->failException(false);

        $this->assertTrue($validator->fails());
        $this->assertNotEmpty($validator->errors());

        $errors = $validator->errors();
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('age', $errors);
    }

    /**
     * 测试 required 规则.
     */
    public function testRequiredRule(): void
    {
        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('name', $validator->errors());
    }

    /**
     * 测试 string 规则.
     */
    public function testStringRule(): void
    {
        $validator = new Validator(
            ['name' => 123],
            ['name' => 'string']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('name', $validator->errors());
    }

    /**
     * 测试 integer 规则.
     */
    public function testIntegerRule(): void
    {
        $validator = new Validator(
            ['age' => 'not_a_number'],
            ['age' => 'integer']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('age', $validator->errors());
    }

    /**
     * 测试 email 规则.
     */
    public function testEmailRule(): void
    {
        $validator = new Validator(
            ['email' => 'invalid_email'],
            ['email' => 'email']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('email', $validator->errors());
    }

    /**
     * 测试 min 规则.
     */
    public function testMinRule(): void
    {
        $validator = new Validator(
            ['age' => 10],
            ['age' => 'min:18']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('age', $validator->errors());
    }

    /**
     * 测试 max 规则.
     */
    public function testMaxRule(): void
    {
        $validator = new Validator(
            ['age' => 100],
            ['age' => 'integer|max:60']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('age', $validator->errors());
    }

    /**
     * 测试 between 规则.
     */
    public function testBetweenRule(): void
    {
        $validator = new Validator(
            ['age' => 5],
            ['age' => 'between:10,20']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('age', $validator->errors());
    }

    /**
     * 测试 in 规则.
     */
    public function testInRule(): void
    {
        $validator = new Validator(
            ['status' => 'pending'],
            ['status' => 'in:active,inactive']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('status', $validator->errors());
    }

    public function testRulesWithMissingArgumentsFailWithoutRuntimeWarnings(): void
    {
        $validator = new Validator(
            [
                'between' => 5,
                'length' => 'abc',
                'digits' => '123',
                'digits_between' => '123',
                'date' => '2023-01-01',
                'gt' => 5,
            ],
            [
                'between' => 'between',
                'length' => 'length',
                'digits' => 'digits',
                'digits_between' => 'digitsBetween:1',
                'date' => 'dateFormat',
                'gt' => 'gt',
            ]
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertSame([
            'between',
            'length',
            'digits',
            'digits_between',
            'date',
            'gt',
        ], array_keys($validator->errors()));
    }

    /**
     * 测试数据设置和获取.
     */
    public function testDataMethod(): void
    {
        $validator = new Validator([], []);
        $validator->failException(false)->batch(true);

        $validator->rule(['name' => 'required', 'age' => 'required'])->data(['name' => 'John', 'age' => 30]);
        $this->assertFalse($validator->fails());
        $this->assertEquals(['name' => 'John', 'age' => 30], $validator->validated());
    }

    /**
     * 测试规则设置.
     */
    public function testRuleMethod(): void
    {
        $validator = new Validator(['name' => 'John'], []);
        $validator->failException(false)->batch(true);

        $validator->rule('name', 'required|string');

        $this->assertFalse($validator->fails());
        $this->assertEquals(['name' => 'John'], $validator->validated());
    }

    /**
     * 测试属性名称自定义.
     */
    public function testAttributeMethod(): void
    {
        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required']
        );
        $validator->failException(false)->batch(true);
        $validator->attribute(['name' => '用户名']);

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('用户名', current($validator->errors()['name']));
    }

    /**
     * 测试自定义错误消息.
     */
    public function testMessageMethod(): void
    {
        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required']
        );
        $validator->failException(false)->batch(true);
        $validator->message(['name.required' => '姓名不能为空']);

        $this->assertTrue($validator->fails());
        $this->assertEquals(['姓名不能为空'], $validator->errors()['name']);
    }

    /**
     * 测试 only 方法.
     */
    public function testOnlyMethod(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'age' => 25, 'email' => 'john@example.com'],
            [
                'name' => 'required|string',
                'age' => 'required|integer',
                'email' => 'required|email',
            ]
        );
        $validator->failException(false)->batch(true);

        $validator->only(['name', 'age']);

        $this->assertFalse($validator->fails());
        $this->assertArrayNotHasKey('email', $validator->validated());
        $this->assertArrayHasKey('name', $validator->validated());
        $this->assertArrayHasKey('age', $validator->validated());
    }

    /**
     * 测试 except 方法.
     */
    public function testExceptMethod(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'age' => 25, 'email' => 'john@example.com'],
            [
                'name' => 'required|string',
                'age' => 'required|integer',
                'email' => 'required|email',
            ]
        );
        $validator->failException(false)->batch(true);
        $validator->except(['email']);

        $this->assertFalse($validator->fails());
        $this->assertArrayNotHasKey('email', $validator->validated());
        $this->assertArrayHasKey('name', $validator->validated());
        $this->assertArrayHasKey('age', $validator->validated());
    }

    /**
     * 测试 append 方法.
     */
    public function testAppendMethod(): void
    {
        $validator = new Validator(
            ['name' => 'John'],
            ['name' => 'required']
        );
        $validator->failException(false)->batch(true);

        $validator->append('name', 'string|min:5');

        $this->assertTrue($validator->fails()); // 因为 "John" 长度小于5
        $this->assertArrayHasKey('name', $validator->errors());
    }

    public function testAppendRulesAreNotMergedRepeatedly(): void
    {
        $validator = new Validator(
            ['name' => 'John'],
            ['name' => 'required']
        );
        $validator->failException(false)->batch(true)->append('name', 'min:5');

        $this->assertTrue($validator->fails());
        $this->assertCount(1, $validator->errors()['name']);
        $this->assertTrue($validator->fails());
        $this->assertCount(1, $validator->errors()['name']);
    }

    /**
     * 测试 remove 方法.
     */
    public function testRemoveMethod(): void
    {
        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required|string|min:5']
        );
        $validator->failException(false)->batch(true);

        $validator->remove('name', 'required'); // 移除 required 规则

        $this->assertFalse($validator->fails()); // 虽然 name 为空，但因为移除了 required 规则，所以验证成功
    }

    /**
     * 测试 failException 方法.
     */
    public function testFailExceptionMethod(): void
    {
        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required']
        );

        $validator->failException(false)->batch(true); // 关闭异常抛出

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('name', $validator->errors());
    }

    /**
     * 测试批量验证
     */
    public function testBatchValidation(): void
    {
        $validator = new Validator(
            ['name' => '', 'email' => 'invalid'],
            ['name' => 'required', 'email' => 'required|email']
        );
        $validator->batch(true)->failException(false);

        $validator->fails();
        $errors = $validator->errors();

        // 批量验证时，应该有多个错误
        $this->assertCount(2, $errors);
        $this->assertArrayHasKey('name', $errors);
        $this->assertArrayHasKey('email', $errors);
    }

    /**
     * 测试扩展验证规则.
     */
    public function testExtendMethod(): void
    {
        $validator = new Validator(
            ['number' => 7],
            ['number' => 'even']
        );
        $validator->failException(false)->batch(true);

        $validator->extend('even', function (string $field, mixed $value) {
            return is_numeric($value) && $value % 2 === 0;
        }, 'The :attribute must be an even number.');

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('number', $validator->errors());
    }

    /**
     * 测试场景功能.
     */
    public function testSceneMethod(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'password' => '123456'],
            [
                'name' => 'required|string',
                'password' => 'required|string|min:8',
            ]
        );
        $validator->failException(false)->batch(true);

        // 定义场景
        $validator->scenes([
            'login' => ['name', 'password'],
        ]);

        $validator->scene('login');

        $this->assertTrue($validator->fails()); // 密码长度不足8位，验证失败
        $this->assertArrayHasKey('password', $validator->errors());
    }

    /**
     * 测试 hasRule 方法.
     */
    public function testHasRuleMethod(): void
    {
        $validator = new Validator(
            [],
            ['name' => 'required|string']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->hasRule('name', 'required'));
        $this->assertTrue($validator->hasRule('name', 'string'));
        $this->assertFalse($validator->hasRule('name', 'email'));
        $this->assertFalse($validator->hasRule('nonexistent', 'required'));
    }

    /**
     * 测试自定义验证消息.
     */
    public function testCustomValidationMessage(): void
    {
        $validator = new Validator(
            ['age' => 10],
            ['age' => 'min:18']
        );
        $validator->failException(false)->batch(true);

        $validator->validateMessage('min', ':attribute 必须大于等于 :rule');

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('必须大于等于', $validator->errors()['age'][0]);
    }

    /**
     * 测试验证器工厂方法.
     */
    public function testMakeFactoryMethod(): void
    {
        $validator = Validator::make(
            ['name' => 'John'],
            ['name' => 'required|string']
        );
        $validator->failException(false)->batch(true);

        $this->assertInstanceOf(Validator::class, $validator);
        $this->assertFalse($validator->fails());
    }

    /**
     * 测试验证异常.
     */
    public function testValidatorException(): void
    {
        $this->expectException(ValidatorException::class);

        $validator = new Validator(
            ['name' => ''],
            ['name' => 'required']
        );
        $validator->failException(true);

        $validator->fails(); // 这会抛出异常
    }

    /**
     * 测试未实现的规则.
     */
    public function testNonExistentRule(): void
    {
        $this->expectException(RuleException::class);

        $validator = new Validator(
            ['name' => 'John'],
            ['name' => 'nonexistent_rule']
        );

        $validator->fails();
    }

    /**
     * 测试验证器创建器回调.
     */
    public function testMakerCallback(): void
    {
        $called = false;

        Validator::maker(function (Validator $validator) use (&$called) {
            $called = true;
        });

        new Validator(['name' => 'John'], ['name' => 'required']);

        $this->assertTrue($called);
    }

    /**
     * 测试翻译器设置.
     */
    public function testSetTranslator(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('has')
            ->willReturn(true);

        $translator->method('trans')->willReturn('名称必须填写');

        $validator = new Validator(['name' => ''], ['name' => 'required']);
        $validator->failException(false)->batch(true);
        $validator->setTranslator($translator)->fails();

        $this->assertEquals('名称必须填写', $validator->errors()['name'][0]);
    }

    public function testGetDataSet(): void
    {
        $dataSet1 = Validator::getDataSet([
            'list' => [
                ['id' => 1, 'name' => 'test1'],
                ['id' => 'errId', 'name' => 'test2'],
            ],
        ], 'list.*.id');

        $dataSet2 = Validator::getDataSet([
            'list' => [
                'items' => [1, 2, [3]],
            ],
        ], 'list.items.*');

        $dataSet3 = Validator::getDataSet([
            'groups' => [
                ['users' => [['id' => 1], ['id' => 2]]],
                ['users' => [['id' => 3]]],
            ],
        ], 'groups.*.users.*.id');

        $this->assertSame([1, 'errId'], $dataSet1);
        $this->assertSame([1, 2, [3]], $dataSet2);
        $this->assertSame([1, 2, 3], $dataSet3);
        $this->assertSame([], Validator::getDataSet([], 'missing.field'));
    }

    public function testValidatedRemovesFailedFields(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'email' => 'invalid'],
            ['name' => 'required|string', 'email' => 'required|email']
        );
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertSame(['name' => 'John'], $validator->validated());
        $this->assertArrayHasKey('email', $validator->errors());
    }

    public function testValidatedTriggersValidationWhenNotRunYet(): void
    {
        $validator = new Validator(
            ['name' => 'John'],
            ['name' => 'required|string']
        );
        $validator->failException(false);

        $this->assertSame(['name' => 'John'], $validator->validated());
        $this->assertSame([], $validator->errors());
    }

    public function testOptionalEmptyFieldSkipsNonRequiredRules(): void
    {
        $validator = new Validator(
            ['email' => ''],
            ['email' => 'email']
        );
        $validator->failException(false);

        $this->assertFalse($validator->fails());
        $this->assertSame(['email' => ''], $validator->validated());
        $this->assertSame([], $validator->errors());
    }

    public function testBatchFalseStopsAfterFirstFailure(): void
    {
        $validator = new Validator(
            ['name' => '', 'email' => 'invalid'],
            ['name' => 'required', 'email' => 'required|email']
        );
        $validator->failException(false)->batch(false);

        $this->assertTrue($validator->fails());
        $this->assertSame(['name'], array_keys($validator->errors()));
    }

    public function testClosureSceneCanMutateValidator(): void
    {
        $validator = new Validator(
            ['name' => 'John', 'password' => '123'],
            ['name' => 'required|string', 'password' => 'required|string|min:8']
        );
        $validator->failException(false)->batch(true)->scenes([
            'profile' => function (Validator $validator) {
                $validator->only(['name']);
            },
        ]);

        $this->assertFalse($validator->scene('profile')->fails());
        $this->assertSame(['name' => 'John'], $validator->validated());
    }

    public function testMissingRequiredFieldFails(): void
    {
        $validator = new Validator([], ['name' => 'required']);
        $validator->failException(false);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('name', $validator->errors());
    }

    public function testPresentFilledAndNullableRules(): void
    {
        $present = new Validator([], ['name' => 'present']);
        $present->failException(false);
        $this->assertTrue($present->fails());

        $nullablePresent = new Validator([], ['name' => 'nullable|present']);
        $nullablePresent->failException(false);
        $this->assertTrue($nullablePresent->fails());

        $filled = new Validator(['name' => ''], ['name' => 'filled']);
        $filled->failException(false);
        $this->assertTrue($filled->fails());

        $missingFilled = new Validator([], ['name' => 'filled']);
        $missingFilled->failException(false);
        $this->assertFalse($missingFilled->fails());

        $nullable = new Validator(['email' => ''], ['email' => 'nullable|email']);
        $nullable->failException(false);
        $this->assertFalse($nullable->fails());
        $this->assertSame([], $nullable->errors());
    }

    public function testConditionalRequiredRules(): void
    {
        $requiredIf = new Validator(['type' => 'company'], ['tax_no' => 'requiredIf:type,company']);
        $requiredIf->failException(false);
        $this->assertTrue($requiredIf->fails());

        $nullableRequiredIf = new Validator(['type' => 'company'], ['tax_no' => 'nullable|requiredIf:type,company']);
        $nullableRequiredIf->failException(false);
        $this->assertTrue($nullableRequiredIf->fails());

        $requiredWith = new Validator(['password' => 'secret'], ['password_confirm' => 'requiredWith:password']);
        $requiredWith->failException(false);
        $this->assertTrue($requiredWith->fails());

        $requiredWithout = new Validator([], ['email' => 'requiredWithout:mobile']);
        $requiredWithout->failException(false);
        $this->assertTrue($requiredWithout->fails());
    }

    public function testCommonScalarRules(): void
    {
        $validator = new Validator([
            'price' => '-12.30',
            'code' => '123456',
            'username' => 'john_doe-1',
            'letters' => 'abcXYZ',
            'payload' => '{"ok":true}',
            'id' => '550e8400-e29b-41d4-a716-446655440000',
        ], [
            'price' => 'numeric',
            'code' => 'digits:6|digitsBetween:4,8',
            'username' => 'alphaDash',
            'letters' => 'alpha',
            'payload' => 'json',
            'id' => 'uuid',
        ]);
        $validator->failException(false)->batch(true);

        $this->assertFalse($validator->fails());
        $this->assertSame([], $validator->errors());
    }

    public function testSameSizeAndDistinctRules(): void
    {
        $validator = new Validator([
            'password' => 'secret',
            'password_confirmation' => 'secret',
            'name' => 'John',
            'roles' => ['admin', 'editor'],
        ], [
            'password_confirmation' => 'same:password',
            'name' => 'size:4',
            'roles' => 'distinct',
        ]);
        $validator->failException(false)->batch(true);

        $this->assertFalse($validator->fails());
        $this->assertSame([], $validator->errors());

        $failed = new Validator([
            'password' => 'secret',
            'password_confirmation' => 'different',
            'roles' => ['admin', 'admin'],
        ], [
            'password_confirmation' => 'same:password',
            'roles' => 'distinct',
        ]);
        $failed->failException(false)->batch(true);

        $this->assertTrue($failed->fails());
        $this->assertArrayHasKey('password_confirmation', $failed->errors());
        $this->assertArrayHasKey('roles', $failed->errors());
    }

    public function testDistinctSupportsWildcardValues(): void
    {
        $validator = new Validator([
            'ids' => [1, 2, 2],
        ], [
            'ids.*' => 'distinct',
        ]);
        $validator->failException(false)->batch(true);

        $this->assertTrue($validator->fails());
        $this->assertArrayHasKey('ids.*', $validator->errors());
    }
}
