<?php

use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\Timer;
use Larmias\Engine\WorkerConfig;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Handler\SseHandler;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server;

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../app.php';

$kernel = new Kernel($app->getContainer());

Kernel::make($app->getContainer())->setDriver(\Larmias\Engine\Swoole\Driver::class, [
    'event_loop_class' => \Workerman\Events\Fiber::class,
])->addWorker(WorkerConfig::build()
    ->setType(WorkerType::HTTP_SERVER)
    ->setHost('0.0.0.0')
    ->setPort(\Larmias\Support\env('HTTP_SERVER_PORT', 9601))
    ->setCallbacks(
        EventBuilder::fromClass(Server::class)
            ->on(Event::ON_WORKER_START, function () {
                Router::get('/', function (ResponseInterface $resp) {
                    return $resp->raw('hello,world!');
                });

                Router::get('/chunk', function (ResponseInterface $resp) {
                    $resp->write('hello1<br/>');
                    $resp->write('hello2<br/>');
                    $resp->write('hello3<br/>');
                    return $resp;
                });

                Router::get('/sleep', function (RequestInterface $request) {
                    $sleepTime = $request->input('time', 3);
                    if ($sleepTime > 0) {
                        sleep($sleepTime);
                    }
                    return 'success';
                });

                Router::get('/sseView', function (RequestInterface $request, ResponseInterface $resp) {
                    return $resp->html(file_get_contents(__DIR__ . '/sse.html'));
                });

                Router::get('/sse', function (RequestInterface $request, ResponseInterface $resp) {
                    return $resp->sse(function (SseHandler $handler) {
                        $i = 0;
                        $tickId = Timer::tick(1000, function () use ($handler, &$i) {
                            $i++;
                            $handler->send('hello' . $i);
                        });
                        Timer::after(3000, function () use ($tickId, $handler) {
                            Timer::del($tickId);
                            $handler->end();
                        });
                    });
                });
            })
            ->build()
    )
)->run();