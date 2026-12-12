<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Http\HttpClient;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Cache\CacheManager;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Cache\Driver\Memory;
use Larmias\Config\Config;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use NeuronAI\HttpClient\HttpRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class FactoryOptionsTest extends TestCase
{
    public function testNamedStoresAreIsolatedEvenForSameDriverClass(): void
    {
        $container = new Container();
        $config = new Config(['cache' => ['default' => 'a', 'stores' => [
            'a' => ['driver' => Memory::class, 'prefix' => 'factory-a:'],
            'b' => ['driver' => Memory::class, 'prefix' => 'factory-b:'],
        ]]]);
        $caches = new CacheManager($container, $config, new EventDispatcher(new ListenerProvider()));
        $container->bind(CacheManagerInterface::class, $caches);
        $history = new StoreFactory($container, $config);
        $workflow = new PersistenceFactory($container, $config);
        $history->cache('a')->set('probe', 'first');
        $workflow->cache('b')->set('probe', 'second');
        self::assertSame('first', $workflow->cache('a')->get('probe'));
        self::assertSame('second', $history->cache('b')->get('probe'));
        $this->expectExceptionMessage('Cache store [missing] is not configured');
        $workflow->cache('missing');
    }

    public function testHttpDriversApplyConfiguredTimeouts(): void
    {
        $config = new Config(['ai' => ['http' => ['timeout' => 17, 'connect_timeout' => 2]]]);
        $factory = new HttpClientFactory(new Container(), $config);
        foreach (['curl', 'auto', 'guzzle'] as $driver) {
            $config->set('ai.http.client', $driver);
            $client = $factory->make();
            self::assertSame(17.0, (new ReflectionProperty($client, 'timeout'))->getValue($client));
            self::assertSame(2.0, (new ReflectionProperty($client, 'connectTimeout'))->getValue($client));
        }
        $client = new HttpClient($this->createStub(ChannelFactoryInterface::class), [], 17, 2);
        $method = new ReflectionMethod($client, 'createClient');
        $request = HttpRequest::post('http://localhost', []);
        self::assertSame(17.0, $method->invoke($client, $request)->getOptions()['timeout']);
        $request = new HttpRequest($request->method, $request->uri, timeout: 4);
        $options = $method->invoke($client, $request)->getOptions();
        self::assertSame(4.0, $options['timeout']);
        self::assertSame(2.0, $options['connect_timeout']);
    }
}
