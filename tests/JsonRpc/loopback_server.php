<?php

declare(strict_types=1);

use Larmias\Di\Container;
use Larmias\Dispatcher\DispatcherFactory;
use Larmias\JsonRpc\JsonParser;
use Larmias\JsonRpc\Protocol\FrameProtocol;
use Larmias\JsonRpc\ServiceCollector;
use LarmiasTest\JsonRpc\Service\UserService;
use Swoole\Server;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$parser = new JsonParser();
$protocol = new FrameProtocol();
$collector = new ServiceCollector(new DispatcherFactory(new Container()));
$collector->registerService(UserService::class);
$server = new Server('127.0.0.1', (int)$argv[1], SWOOLE_BASE);
$server->set([
    'worker_num' => 1,
    'open_length_check' => true,
    'package_length_type' => 'N',
    'package_length_offset' => 0,
    'package_body_offset' => 0,
]);
$server->on('receive', static function (Server $server, int $fd, int $reactorId, string $packet) use ($protocol, $parser, $collector): void {
    $request = $parser->decodeRequest($protocol->unpack($packet));
    $response = $collector->dispatch($request);
    $server->send($fd, $protocol->pack($parser->encodeResponse($response)));
});
$server->start();
