<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Demo\Support;

use Larmias\Contracts\Tcp\ConnectionInterface;
use Throwable;

use function count;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function microtime;
use function sprintf;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 控制台连接池与客户端协议分发。
 *
 * 不启用 SocketIO 层：浏览器用原生 WebSocket，帧格式是自定义的
 * { action, ... } 上行与 { event, data } 下行。
 */
final class ConsoleHub
{
    private const LOG_LIMIT = 200;

    /** @var array<int, ConnectionInterface> */
    private array $connections = [];

    /** @var list<array<string, mixed>> */
    private array $logs = [];

    private ?BotRunner $runner = null;

    public function __construct(private readonly MessageStore $store)
    {
    }

    public function bindRunner(BotRunner $runner): void
    {
        $this->runner = $runner;
    }

    public function open(ConnectionInterface $connection): void
    {
        $this->connections[$connection->getId()] = $connection;
        $this->send($connection, 'bootstrap', $this->bootstrap());
    }

    public function close(ConnectionInterface $connection): void
    {
        unset($this->connections[$connection->getId()]);
    }

    public function message(ConnectionInterface $connection, string $payload): void
    {
        $data = json_decode($payload, true);

        if (! is_array($data)) {
            $this->sendLog($connection, 'warn', '收到无法解析的帧');

            return;
        }

        $action = is_string($data['action'] ?? null) ? $data['action'] : '';

        try {
            if ($action === 'bootstrap') {
                $this->send($connection, 'bootstrap', $this->bootstrap());
            } elseif ($action === 'reply') {
                $this->reply($connection, $data);
            } elseif ($action === 'connect') {
                $this->runner?->reconnect();
            } elseif ($action === 'disconnect') {
                $this->runner?->disconnect();
            } elseif ($action === 'clear') {
                $this->clear();
            } elseif ($action === 'ping') {
                $this->send($connection, 'pong', ['time' => microtime(true)]);
            } else {
                $this->sendLog($connection, 'warn', sprintf('未知指令：%s', $action === '' ? '(空)' : $action));
            }
        } catch (Throwable $e) {
            $this->sendLog($connection, 'error', '处理指令失败：' . $e->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function broadcast(string $event, array $data): void
    {
        if ($this->connections === []) {
            return;
        }

        $payload = $this->encode($event, $data);

        foreach ($this->connections as $id => $connection) {
            try {
                if ($connection->send($payload) === false) {
                    unset($this->connections[$id]);
                }
            } catch (Throwable) {
                unset($this->connections[$id]);
            }
        }
    }

    /**
     * 写入一条协议日志，同时保留最近 200 条供页面重连后补齐。
     */
    public function log(string $level, string $text, ?float $time = null): void
    {
        $entry = [
            'level' => $level,
            'text' => $text,
            'time' => $time ?? microtime(true),
        ];

        $this->logs[] = $entry;

        if (count($this->logs) > self::LOG_LIMIT) {
            $this->logs = array_slice($this->logs, -self::LOG_LIMIT);
        }

        $this->broadcast('log', $entry);
    }

    public function connectionCount(): int
    {
        return count($this->connections);
    }

    /**
     * @return array<string, mixed>
     */
    private function bootstrap(): array
    {
        return [
            'status' => $this->runner?->status() ?? [],
            'messages' => $this->store->all(),
            'logs' => $this->logs,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function reply(ConnectionInterface $connection, array $data): void
    {
        $seq = (int) ($data['id'] ?? 0);
        $text = trim((string) ($data['text'] ?? ''));
        $mode = is_string($data['mode'] ?? null) ? $data['mode'] : 'send';

        if ($text === '') {
            $this->sendLog($connection, 'warn', '回复内容不能为空');

            return;
        }

        if (mb_strlen($text) > 4000) {
            $this->sendLog($connection, 'warn', '回复内容过长，请控制在 4000 字以内');

            return;
        }

        if (! in_array($mode, ['send', 'reply'], true)) {
            $mode = 'send';
        }

        $this->runner?->reply($seq, $text, $mode);
    }

    private function clear(): void
    {
        $this->store->clear();
        $this->broadcast('clear', ['time' => microtime(true)]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function send(ConnectionInterface $connection, string $event, array $data): void
    {
        try {
            $connection->send($this->encode($event, $data));
        } catch (Throwable) {
            unset($this->connections[$connection->getId()]);
        }
    }

    private function sendLog(ConnectionInterface $connection, string $level, string $text): void
    {
        $this->send($connection, 'log', [
            'level' => $level,
            'text' => $text,
            'time' => microtime(true),
        ]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function encode(string $event, array $data): string
    {
        return (string) json_encode(
            ['event' => $event, 'data' => $data],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }
}
