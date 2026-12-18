<?php

declare(strict_types=1);

namespace Larmias\Client\WebSocket;

use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\Contracts\ProtocolInterface;
use RuntimeException;

use function ord;
use function strlen;
use function substr;
use function unpack;

class Protocol implements ProtocolInterface
{
    public function input(mixed $data): int
    {
        if (strlen($data) < 2) {
            return 0;
        }

        $secondByte = ord($data[1]);

        $payloadLen = $secondByte & 0x7F;
        $offset = 2;

        if ($payloadLen === 126) {
            if (strlen($data) < 4) {
                return 0;
            }
            $payloadLen = unpack('n', substr($data, 2, 2))[1];
            if ($payloadLen < 126) {
                throw new ProtocolException('Invalid WebSocket frame: non-minimal length encoding');
            }
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if (strlen($data) < 10) {
                return 0;
            }
            // RFC 6455：64 位长度的最高位必须为 0，否则 unpack('J') 会得到负数导致死等
            if ((ord($data[2]) & 0x80) !== 0) {
                throw new ProtocolException('Invalid WebSocket frame: payload length exceeds 63 bits');
            }
            $payloadLen = unpack('J', substr($data, 2, 8))[1];
            if ($payloadLen <= 65535) {
                throw new ProtocolException('Invalid WebSocket frame: non-minimal length encoding');
            }
            $offset = 10;
        }

        $masked = ($secondByte & 0x80) !== 0;
        if ($masked) {
            $offset += 4;
        }

        // 返回声明的完整长度，即使 payload 还没收全：ProtocolHandler 需要据此做包大小上限检查
        return $offset + $payloadLen;
    }

    public function pack(mixed $data): string
    {
        if ($data instanceof Frame) {
            return $data->encode();
        }

        if (is_string($data)) {
            return Frame::text($data)->encode();
        }

        throw new RuntimeException('Invalid data type for WebSocket pack');
    }

    public function unpack(string $data): Frame
    {
        try {
            return Frame::decode($data, false);
        } catch (RuntimeException $e) {
            // 统一成协议异常，调用方才能区分"帧非法"与"读取超时"
            throw new ProtocolException($e->getMessage(), (int) $e->getCode(), $e);
        }
    }
}
