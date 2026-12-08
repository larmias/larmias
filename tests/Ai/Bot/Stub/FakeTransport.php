<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Stub;

use JsonException;
use Larmias\Ai\Bot\Contracts\TransportInterface;
use Larmias\Ai\Bot\Protocol;

use function array_merge;
use function array_shift;
use function count;
use function in_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_UNICODE;

/**
 * 内存传输桩：记录上行帧，按命令自动回执，可注入下行帧。
 */
class FakeTransport implements TransportInterface
{
    /** @var array<int, array<string, mixed>> */
    public array $sent = [];

    /** @var array<int, string> */
    public array $inbox = [];

    public bool $connected = false;

    /** 是否自动回执认证 / 心跳 / 主动推送 / 上传命令 */
    public bool $autoAck = true;

    /** 是否自动回执回调回复（默认关闭，便于测试串行队列） */
    public bool $autoAckReplies = false;

    /** @var array<string, array<string, mixed>> 命令名 => 回执 body */
    public array $responses = [];

    /** @var array<string, array<string, mixed>> 命令名 => 回执照覆盖字段 */
    public array $ackOverrides = [];

    public bool $sendResult = true;

    public function connect(): bool
    {
        $this->connected = true;

        return true;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function isAsync(): bool
    {
        return false;
    }

    public function send(string $payload): bool
    {
        $frame = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        $this->sent[] = $frame;

        $reqId = $frame['headers']['req_id'] ?? null;
        $cmd = is_string($frame['cmd'] ?? null) ? $frame['cmd'] : '';

        if ($this->autoAck && is_string($reqId) && $this->shouldAutoAck($cmd)) {
            $ack = array_merge(
                ['headers' => ['req_id' => $reqId], 'errcode' => 0, 'errmsg' => 'ok'],
                $this->ackOverrides[$cmd] ?? []
            );

            if (isset($this->responses[$cmd])) {
                $ack['body'] = $this->responses[$cmd];
            }

            $this->inbox[] = json_encode($ack, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $this->sendResult;
    }

    public function receive(?float $timeout = null): ?string
    {
        return array_shift($this->inbox);
    }

    public function close(): void
    {
        $this->connected = false;
    }

    /**
     * @param array<string, mixed> $frame
     * @throws JsonException
     */
    public function push(array $frame): void
    {
        $this->inbox[] = json_encode($frame, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public function pushRaw(string $payload): void
    {
        $this->inbox[] = $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function framesOf(string $cmd): array
    {
        $frames = [];

        foreach ($this->sent as $frame) {
            if (($frame['cmd'] ?? null) === $cmd) {
                $frames[] = $frame;
            }
        }

        return $frames;
    }

    public function lastFrame(): ?array
    {
        return $this->sent === [] ? null : $this->sent[count($this->sent) - 1];
    }

    private function shouldAutoAck(string $cmd): bool
    {
        if ($cmd === '') {
            return false;
        }

        if (str_starts_with($cmd, 'aibot_respond')) {
            return $this->autoAckReplies;
        }

        return in_array($cmd, [
            Protocol::CMD_SUBSCRIBE,
            Protocol::CMD_PING,
            Protocol::CMD_SEND_MSG,
            Protocol::CMD_UPLOAD_INIT,
            Protocol::CMD_UPLOAD_CHUNK,
            Protocol::CMD_UPLOAD_FINISH,
        ], true);
    }
}
