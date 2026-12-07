<?php

use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\EngineConfig;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server as HttpServer;
use Larmias\Contracts\Http\OnRequestInterface;

$app = require __DIR__ . '/../app.php';

$kernel = new Kernel($app->getContainer());

$kernel->setConfig(EngineConfig::build(config: [
    'driver' => \Larmias\Engine\Swoole\Driver::class,
    'workers' => [
        [
            'name' => 'http',
            'type' => WorkerType::HTTP_SERVER,
            'host' => '0.0.0.0',
            'port' => \Larmias\Support\env('HTTP_SERVER_PORT', 9601),
            'settings' => [
                'worker_num' => 1,
                'open_heartbeat_check' => true,
                'heartbeat_check_interval' => 1,
                'heartbeat_idle_time' => 3,
                'heartbeat_ignore_processing' => true,
            ],
            'callbacks' => [
                Event::ON_REQUEST => [HttpServer::class, OnRequestInterface::ON_REQUEST],
            ]
        ],
    ],
    'settings' => [
        // \Larmias\Engine\Constants::OPTION_EVENT_LOOP_CLASS => \Larmias\Engine\WorkerMan\EventDriver\Select::class,
    ],
    'callbacks' => [
        Event::ON_WORKER_START => function () {
            Router::group(function () {
                function trace_db(): void
                {
                    \LarmiasTest\Database\Model\UserModel::get();
                    \LarmiasTest\Database\Model\UserModel::first();
                }

                function trace_error(): void
                {
                    throw new RuntimeException('error');
                }

                function trace_log(): void
                {
                    /** @var LoggerInterface $logger */
                    $logger = \Larmias\Support\make(LoggerInterface::class);
                    $logger->info('hello');
                    $logger->debug('debug info');
                    $logger->notice('world');
                }

                function trace_debug(): void
                {
                    \Larmias\Trace\trace('hello trace1');
                    \Larmias\Trace\trace('hello trace2');
                }

                function trace_cache(): void
                {
                    /** @var CacheInterface $cache */
                    $cache = \Larmias\Support\make(CacheInterface::class);
                    $cache->set('test', 1);
                    $cache->set('test2', 1, 3);
                    $cache->get('test');
                    $cache->has('test');
                    $cache->delete('test');
                    $cache->increment('test');
                    $cache->decrement('test');
                    $cache->setMultiple(['key1' => 'value1', 'key2' => 'value2']);
                    $cache->setMultiple(['key1_e' => 'value1', 'key2_e' => 'value2'], 3);
                    $cache->getMultiple(['key1', 'key2']);
                    $cache->deleteMultiple(['key1', 'key2']);
                    $cache->remember('new_key', 1, 3);
                    $cache->clear();
                }

                function trace_redis(): void
                {
                    /** @var \Larmias\Redis\Redis $cache */
                    $redis = \Larmias\Support\make(\Larmias\Redis\Redis::class);
                    $redis->get('test');
                    $redis->set('test', 1);
                    $redis->del('test');
                    $redis->exists('test');
                }

                Router::get('/', function () {
                    trace_db();
                    trace_log();
                    trace_debug();
                    trace_cache();
                    trace_redis();
                    trace_error();
                });

                Router::get('/db', function () {
                    trace_db();
                    return 'hello,db!';
                });
                Router::get('/error', function () {
                    trace_error();
                });
                Router::get('/log', function () {
                    trace_log();
                    return 'hello,log!';
                });
                Router::get('/debug', function () {
                    \Larmias\Trace\trace('hello trace');
                    return 'hello,debug!';
                });
                Router::get('/cache', function () {
                    trace_cache();
                    return 'hello,cache!';
                });

                Router::get('/redis', function () {
                    trace_redis();
                    return 'hello,redis!';
                });
            });
        }
    ],
]));

$kernel->run();