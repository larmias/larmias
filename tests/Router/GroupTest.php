<?php

declare(strict_types=1);

namespace LarmiasTest\RouterTest;

use Larmias\Routing\Group;
use PHPUnit\Framework\Attributes\Group as PhpUnitGroup;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[PhpUnitGroup('unit')]
class GroupTest extends TestCase
{
    private Group $group;

    protected function setUp(): void
    {
        $this->group = new Group();
    }

    public function testCreate(): void
    {
        $this->group->create(['prefix' => '/api']);
        $groupNumbers = $this->group->getGroupNumbers();

        $this->assertIsArray($groupNumbers);
        $this->assertEmpty($groupNumbers); // 因为回调执行后会移除最后一个元素
    }

    public function testCreateWithCallback(): void
    {
        $callbackExecuted = false;
        $this->group->create(['prefix' => '/api'], function ($groupNumbers) use (&$callbackExecuted) {
            $callbackExecuted = true;
            $this->assertIsArray($groupNumbers);
        });

        $this->assertTrue($callbackExecuted);
    }

    public function testGetGroupNumbers(): void
    {
        $this->assertIsArray($this->group->getGroupNumbers());
        $this->assertEmpty($this->group->getGroupNumbers());
    }

    public function testSetOption(): void
    {
        $this->group->create(['prefix' => '/api']);
        $this->group->setOption(0, ['namespace' => 'App\Controllers']);

        $options = $this->group->getOption([0]);
        $this->assertContains('/api', $options['prefix']);
        $this->assertContains('App\Controllers', $options['namespace']);
    }

    public function testSetOptionForNonExistentGroup(): void
    {
        $this->group->setOption(999, ['prefix' => '/api']);

        // 确保没有崩溃，选项没有被设置
        $options = $this->group->getOption([999]);
        $this->assertEmpty($options);
    }

    public function testGetOption(): void
    {
        $this->group->create(['prefix' => '/api', 'middleware' => ['auth']]);
        $options = $this->group->getOption([0]);

        $this->assertContains('/api', $options['prefix']);
        $this->assertContains('auth', $options['middleware']);
    }

    public function testGetOptionWithMultipleGroups(): void
    {
        $this->group->create(['prefix' => '/api', 'middleware' => ['auth']]);
        $this->group->create(['prefix' => '/v2', 'namespace' => 'V2']);

        $options = $this->group->getOption([0, 1]);
        $this->assertIsArray($options);
    }

    public function testGetOptionWithEmptyGroupNumbers(): void
    {
        $options = $this->group->getOption([]);
        $this->assertEmpty($options);
    }

    public function testGetOptionWithNonExistentGroup(): void
    {
        $options = $this->group->getOption([999]);
        $this->assertEmpty($options);
    }

    public function testMergeOption(): void
    {
        $result = Group::mergeOption([], ['prefix' => '/api', 'middleware' => ['auth']]);
        $this->assertContains('/api', $result['prefix']);
        $this->assertContains('auth', $result['middleware']);

        $result = Group::mergeOption(['prefix' => '/api', 'middleware' => ['auth']], ['namespace' => 'App\Controllers']);
        $this->assertContains('/api', $result['prefix']);
        $this->assertContains('auth', $result['middleware']);
        $this->assertContains('App\Controllers', $result['namespace']);
    }

    public function testMergeOptionWithArrayValues(): void
    {
        $result = Group::mergeOption(['middleware' => ['auth']], ['middleware' => ['guest']]);
        $this->assertContains('auth', $result['middleware']);
        $this->assertContains('guest', $result['middleware']);
        $this->assertCount(2, $result['middleware']);
    }

    public function testMergeOptionWithEmptyFirst(): void
    {
        $result = Group::mergeOption([], ['prefix' => '/api']);
        $this->assertContains('/api', $result['prefix']);
    }

    public function testMergeOptionWithEmptySecond(): void
    {
        $result = Group::mergeOption(['prefix' => '/api'], []);
        $this->assertContains('/api', $result['prefix']);
    }

    public function testMergeOptionWithNonArrayValue(): void
    {
        $result = Group::mergeOption(['prefix' => ['/api']], ['prefix' => '/v2']);
        $this->assertContains('/api', $result['prefix']);
        $this->assertContains('/v2', $result['prefix']);
    }

    public function testCreateMultipleGroups(): void
    {
        $this->group->create(['prefix' => '/api']);
        $this->group->create(['prefix' => '/admin']);

        $options = $this->group->getOption([0]);
        $this->assertContains('/api', $options['prefix']);

        $options = $this->group->getOption([1]);
        $this->assertContains('/admin', $options['prefix']);
    }

    public function testSetOptionMultipleTimes(): void
    {
        $this->group->create(['prefix' => '/api']);
        $this->group->setOption(0, ['namespace' => 'App\Controllers']);
        $this->group->setOption(0, ['middleware' => ['auth']]);

        $options = $this->group->getOption([0]);
        $this->assertContains('/api', $options['prefix']);
        $this->assertContains('App\Controllers', $options['namespace']);
        $this->assertContains('auth', $options['middleware']);
    }

    public function testGroupNumberIncrement(): void
    {
        $this->group->create(['prefix' => '/api']);
        $this->group->create(['prefix' => '/v2']);
        $this->group->create(['prefix' => '/v3']);

        // 测试内部计数器正确递增
        $reflection = new ReflectionClass($this->group);
        $groupNumberProperty = $reflection->getProperty('groupNumber');
        $groupNumberProperty->setAccessible(true);
        $this->assertEquals(2, $groupNumberProperty->getValue($this->group));
    }

    public function testGroupStackIsCleanedWhenCallbackThrows(): void
    {
        try {
            $this->group->create(['prefix' => '/api'], static function () {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected callback exception.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame([], $this->group->getGroupNumbers());
    }
}
