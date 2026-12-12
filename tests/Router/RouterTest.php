<?php

declare(strict_types=1);

namespace LarmiasTest\RouterTest;

use Larmias\Di\Container;
use Larmias\Routing\Dispatched;
use Larmias\Routing\Exceptions\RouteException;
use Larmias\Routing\Router;
use Larmias\Routing\Rule;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class RouterTest extends TestCase
{
    protected Router $router;

    protected function setUp(): void
    {
        $this->router = Container::getInstance()->make(Router::class, [], true);
    }

    public function testRuleMatch(): void
    {
        $this->router->rule('GET', '', fn () => []);
        $this->router->rule('GET', 'test/1', fn () => []);
        $this->router->rule('GET', '/test/2', fn () => []);
        $this->router->rule('GET', '/test/2', fn () => [])->prefix('prefix1');
        $this->router->rule('GET', '/test/2', fn () => [])->prefix('prefix2/');
        $this->router->rule('GET', '/test/2', fn () => [])->prefix('/prefix3/');

        $dispatched = $this->router->dispatch('GET', '/');
        $this->assertSame(1, $dispatched->status);

        $dispatched = $this->router->dispatch('GET', '/test/1');
        $this->assertSame(1, $dispatched->status);

        $dispatched = $this->router->dispatch('GET', '/test/2');
        $this->assertSame(1, $dispatched->status);

        $dispatched = $this->router->dispatch('GET', '/prefix1/test/2');
        $this->assertSame(1, $dispatched->status);

        $dispatched = $this->router->dispatch('GET', '/prefix2/test/2');
        $this->assertSame(1, $dispatched->status);

        $dispatched = $this->router->dispatch('GET', '/prefix3/test/2');
        $this->assertSame(1, $dispatched->status);
    }

    public function testRuleWithMultipleMethods(): void
    {
        $this->router->rule(['GET', 'POST'], '/test', 'TestController@index');
        $rules = $this->router->getRules();

        $this->assertCount(2, $rules);
        $this->assertEquals('GET', $rules[0]->getMethod());
        $this->assertEquals('POST', $rules[1]->getMethod());
    }

    public function testRuleWithEmptyRoute(): void
    {
        $this->router->rule('GET', '', 'TestController@index');
        $this->router->collectGroup();
        $rules = $this->router->getRules();

        $this->assertEquals('/', $rules[0]->getRoute());
    }

    public function testPrefix(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->prefix('/api');
        $rules = $this->router->getRules();

        $this->router->collectGroup();
        $this->assertEquals('/api/test', $rules[0]->getRoute());
    }

    public function testName(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->name('test.route');
        $rule = $this->router->getRule('test.route');

        $this->assertInstanceOf(Rule::class, $rule);
        $this->assertEquals('test.route', $rule->getName());
    }

    public function testMiddleware(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->middleware('auth');
        $rules = $this->router->getRules();

        $this->assertContains('auth', $rules[0]->getOption('middleware'));
    }

    public function testMultipleMiddleware(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->middleware(['auth', 'guest']);
        $rules = $this->router->getRules();

        $this->assertContains('auth', $rules[0]->getOption('middleware'));
        $this->assertContains('guest', $rules[0]->getOption('middleware'));
    }

    public function testNamespace(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->namespace('App\Controllers');
        $rules = $this->router->getRules();

        $this->assertEquals('App\Controllers', $rules[0]->getOption('namespace'));
    }

    public function testGetRule(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')->name('test.route');

        $rule = $this->router->getRule('test.route');
        $this->assertInstanceOf(Rule::class, $rule);

        $rule = $this->router->getRule(0);
        $this->assertInstanceOf(Rule::class, $rule);

        $rule = $this->router->getRule('nonexistent');
        $this->assertNull($rule);
    }

    public function testGroupWithCallable(): void
    {
        $this->router->group(function ($router) {
            $router->rule('GET', '/grouped', 'GroupedController@index');
        });

        $rules = $this->router->getRules();
        $this->assertCount(1, $rules);
        $this->assertEquals('GET', $rules[0]->getMethod());
        $this->assertEquals('/grouped', $rules[0]->getRoute());
    }

    public function testGroupWithPrefix(): void
    {
        $this->router->group('/api', function ($router) {
            $router->rule('GET', '/test', 'TestController@index');
        });

        $rules = $this->router->getRules();
        $this->assertCount(1, $rules);

        $this->router->collectGroup();
        $this->assertEquals('/api/test', $rules[0]->getRoute());
    }

    public function testGroupWithArrayOptions(): void
    {
        $this->router->group(['prefix' => '/api', 'namespace' => 'Api'], function ($router) {
            $router->rule('GET', '/test', 'TestController@index');
        });

        $rules = $this->router->getRules();
        $this->assertCount(1, $rules);

        $this->router->collectGroup();
        $this->assertEquals('/api/test', $rules[0]->getRoute());
        $this->assertEquals('Api', $rules[0]->getOption('namespace'));
    }

    public function testDispatch(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index');

        $dispatched = $this->router->dispatch('GET', '/test');
        $this->assertInstanceOf(Dispatched::class, $dispatched);
    }

    public function testDispatchWithEmptyRoute(): void
    {
        $this->router->rule('GET', '/', 'TestController@index');

        $dispatched = $this->router->dispatch('GET', '');
        $this->assertInstanceOf(Dispatched::class, $dispatched);
    }

    public function testGetRules(): void
    {
        $this->router->rule('GET', '/test1', 'TestController@index');
        $this->router->rule('POST', '/test2', 'TestController@store');

        $rules = $this->router->getRules();
        $this->assertCount(2, $rules);
        $this->assertInstanceOf(Rule::class, $rules[0]);
        $this->assertInstanceOf(Rule::class, $rules[1]);
    }

    public function testAddOptionWithoutRule(): void
    {
        $this->expectException(RouteException::class);
        $this->router->prefix('/api');
    }

    public function testRuleWithGroupAndOptions(): void
    {
        $this->router->group(['prefix' => '/api', 'middleware' => 'auth'], function ($router) {
            $router->rule('GET', '/test', 'TestController@index')
                ->middleware('guest')
                ->name('api.test');
        });

        $rules = $this->router->getRules();
        $this->assertCount(1, $rules);

        $this->router->collectGroup();

        // 检查路由是否正确合并了前缀
        $this->assertEquals('/api/test', $rules[0]->getRoute());

        // 检查中间件是否正确合并
        $middlewares = $rules[0]->getOption('middleware');
        $this->assertContains('auth', $middlewares);
        $this->assertContains('guest', $middlewares);

        // 检查命名是否正确设置
        $rule = $this->router->getRule('api.test');
        $this->assertInstanceOf(Rule::class, $rule);
    }

    public function testRuleWithOptions(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index')
            ->prefix('/api')
            ->name('api.test')
            ->middleware(['auth', 'guest'])
            ->namespace('App\Http\Controllers');

        $rules = $this->router->getRules();
        $this->assertCount(1, $rules);

        $this->router->collectGroup();

        $this->assertEquals('/api/test', $rules[0]->getRoute());
        $this->assertEquals('api.test', $rules[0]->getName());
        $this->assertContains('auth', $rules[0]->getOption('middleware'));
        $this->assertContains('guest', $rules[0]->getOption('middleware'));
        $this->assertEquals('App\Http\Controllers', $rules[0]->getOption('namespace'));
    }

    public function testDispatchNotFound(): void
    {
        $this->router->rule('GET', '/test', 'TestController@index');

        $dispatched = $this->router->dispatch('GET', '/nonexistent');
        $this->assertInstanceOf(Dispatched::class, $dispatched);
        $this->assertNull($dispatched->rule);
    }

    public function testDispatchMethodNotAllowed(): void
    {
        $this->router->rule('POST', '/test', 'TestController@index');

        $dispatched = $this->router->dispatch('GET', '/test');
        $this->assertInstanceOf(Dispatched::class, $dispatched);
    }
}
