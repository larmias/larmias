<?php

declare(strict_types=1);

use Larmias\Client\Runtime;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Swoole\Driver;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\WorkerConfig;
use LarmiasTest\Ai\Bot\Demo\Support\BotRunner;
use LarmiasTest\Ai\Bot\Demo\Support\ConsoleHub;
use LarmiasTest\Ai\Bot\Demo\Support\DemoConfig;
use LarmiasTest\Ai\Bot\Demo\Support\MediaStore;
use LarmiasTest\Ai\Bot\Demo\Support\MessageStore;

/**
 * 控制台 WebSocket 服务 + 机器人长连接。
 *
 * 启动：php tests/Ai/Bot/Demo/ws_server.php
 * 连接：ws://127.0.0.1:9604
 *
 * 机器人连接、消息缓冲、控制台会话都在这个进程内；
 * 页面由 http_server.php 单独提供。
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
$wsPort = DemoConfig::wsPort();
$runtime = dirname(__DIR__, 3) . '/App/runtime';

Kernel::make($container)
    ->setDriver(Driver::class, [
        // Swoole 的协程 SSL 不读系统证书库，wss 握手会卡在证书校验
        // （ssl_verify ERRNO 1014: unable to get local issuer certificate），表现为一直「连接中」。
        // 关掉 SSL hook 后由 PHP OpenSSL 完成 TLS 握手，之后收发仍然走协程。
        'swoole_hook_flags' => SWOOLE_HOOK_ALL & ~SWOOLE_HOOK_SSL,
    ])
    ->addWorker(
        WorkerConfig::build()
            ->setName('bot-demo-ws')
            ->setType(WorkerType::WEBSOCKET_SERVER)
            ->setHost($host)
            ->setPort($wsPort)
            ->setSettings([
                // 同一个机器人只允许一条长连接，这里必须单进程
                'count' => 1,
                'worker_num' => 1,
                'pid_file' => $runtime . '/bot-demo-ws.pid',
                'log_file' => $runtime . '/bot-demo-ws.log',
            ])
            ->setCallbacks(
            // 不挂 WebSocketServer\Server：它会初始化 SocketIO 处理器并下发 engine.io 握手包，
            // 与这里的原生 WebSocket 协议冲突。连接由 ConsoleHub 自己维护。
                EventBuilder::make()
                    ->on(Event::ON_WORKER_START, function () use ($container): void {
                        bootBotDemo($container);
                    })
                    ->on(Event::ON_OPEN, function (ConnectionInterface $connection) use ($container): void {
                        $container->get(ConsoleHub::class)->open($connection);
                    })
                    ->on(Event::ON_MESSAGE, function (ConnectionInterface $connection, FrameInterface $frame) use ($container): void {
                        $container->get(ConsoleHub::class)->message($connection, (string)$frame->getData());
                    })
                    ->on(Event::ON_CLOSE, function (ConnectionInterface $connection) use ($container): void {
                        $container->get(ConsoleHub::class)->close($connection);
                    })
                    ->build()
            )
    )
    ->run();

/**
 * 在 WS worker 内装配控制台与机器人。
 */
function bootBotDemo(ContainerInterface $container): void
{
    // 必须在创建传输之前注入：WebSocketTransport 构造时据此决定异步还是同步
    Runtime::setEventLoop($container->get(EventLoopInterface::class));
    Runtime::setTimer($container->get(TimerInterface::class));
    Runtime::setCoroutine($container->get(CoroutineInterface::class));

    DemoConfig::register($container);

    $store = new MessageStore();
    $hub = new ConsoleHub($store);
    $media = new MediaStore(DemoConfig::mediaPath());
    $runner = new BotRunner($container, $store, $hub, $media);
    $hub->bindRunner($runner);

    $container->bind(ConsoleHub::class, $hub);
    $container->bind(MessageStore::class, $store);
    $container->bind(MediaStore::class, $media);
    $container->bind(BotRunner::class, $runner);

    $runner->start();

    echo sprintf(
        "控制台 WS 已启动：ws://%s:%d\n  BotID：%s\n  页面：http://%s:%d\n",
        DemoConfig::host(),
        DemoConfig::wsPort(),
        DemoConfig::botId(),
        DemoConfig::host(),
        DemoConfig::port()
    );
}
