<?php

declare(strict_types=1);

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Swoole\Driver;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\WorkerConfig;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server as HttpServer;
use LarmiasTest\Ai\Bot\Demo\Support\DemoConfig;
use LarmiasTest\Ai\Bot\Demo\Support\MediaStore;

/**
 * 控制台页面服务。
 *
 * 启动：php tests/Ai/Bot/Demo/http_server.php
 * 打开：http://127.0.0.1:9603
 *
 * 只返回 index.html，不持有机器人连接与消息状态；
 * 所有动态操作都由 ws_server.php 的 WebSocket 服务承担。
 */

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../../../app.php';

// 校验放在应用引导之后：类扫描会以子进程重新执行本脚本，子进程环境不完整
$error = DemoConfig::validate();

if ($error !== null) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}

$container = $app->getContainer();

$host = DemoConfig::host();
$port = DemoConfig::port();
$wsPort = DemoConfig::wsPort();
$runtime = dirname(__DIR__, 3) . '/App/runtime';

Kernel::make($container)
    ->setDriver(Driver::class, [])
    ->addWorker(
        WorkerConfig::build()
            ->setName('bot-demo-http')
            ->setType(WorkerType::HTTP_SERVER)
            ->setHost($host)
            ->setPort($port)
            ->setSettings([
                'count' => 1,
                'worker_num' => 1,
                'pid_file' => $runtime . '/bot-demo-http.pid',
                'log_file' => $runtime . '/bot-demo-http.log',
            ])
            ->setCallbacks(
                EventBuilder::fromClass(HttpServer::class)
                    ->on(Event::ON_WORKER_START, function ($worker) use ($wsPort, $host, $port): void {
                        $mediaPath = DemoConfig::mediaPath();

                        // 路由按 worker 名分组，HTTP 分发器用 worker 名取路由表
                        Router::addServer($worker->getName(), static function () use ($wsPort, $mediaPath): void {
                            Router::get('/', function (ResponseInterface $response) use ($wsPort) {
                                $page = __DIR__ . '/index.html';

                                if (! is_file($page)) {
                                    return $response->raw('index.html 不存在', 'utf-8');
                                }

                                $html = str_replace(
                                    '__WS_PORT__',
                                    (string) $wsPort,
                                    (string) file_get_contents($page)
                                );

                                return $response->html($html);
                            });

                            // 收到的媒体文件按 id 定位后下载，文件由 ws_server 落盘
                            Router::get('/media', function (RequestInterface $request, ResponseInterface $response) use ($mediaPath) {
                                $file = (new MediaStore($mediaPath))->find(trim((string) $request->query('id', '')));

                                if ($file === null) {
                                    return $response->json(['error' => '文件不存在或已被清理']);
                                }

                                return $response->download($file['path'], $file['name']);
                            });
                        });

                        echo sprintf("页面服务已启动：http://%s:%d\n", $host, $port);
                    })
                    ->build()
            )
    )
    ->run();
