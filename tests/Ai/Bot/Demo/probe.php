<?php

declare(strict_types=1);

use Larmias\Ai\Bot\BotClient;
use Larmias\Ai\Bot\Transport\WebSocketTransport;
use LarmiasTest\Ai\Bot\Demo\Support\DemoConfig;

/**
 * 连接探测：不启动任何服务，直接用同步传输连一次并完成订阅认证。
 *
 * 用途：区分「网络 / 凭证问题」和「服务集成问题」。
 *   php tests/Ai/Bot/Demo/probe.php
 *
 * 成功输出「认证成功」说明凭证与网络都正常，问题在服务端；
 * 失败会打印具体异常，按提示排查。
 */

require __DIR__ . '/../../../../vendor/autoload.php';

$error = DemoConfig::validate();

if ($error !== null) {
    fwrite(STDERR, $error . PHP_EOL);
    exit(1);
}

$transport = new WebSocketTransport(DemoConfig::wsUrl(), [
    'async' => false,
    'timeout' => 10.0,
]);

$bot = new BotClient([
    'bot_id' => DemoConfig::botId(),
    'secret' => DemoConfig::secret(),
    'ws_url' => DemoConfig::wsUrl(),
    'request_timeout' => 10,
], $transport);

$bot->on('connected', static function (): void {
    echo "[evt] WebSocket 已连接，等待认证回执…\n";
});

$start = microtime(true);

try {
    $bot->connect();
    printf("[ok] 认证成功，耗时 %.2fs，BotID=%s\n", microtime(true) - $start, $bot->getBotId());
} catch (Throwable $e) {
    printf("[fail] %s: %s\n", get_class($e), $e->getMessage());
    exit(2);
} finally {
    $bot->disconnect();
}
