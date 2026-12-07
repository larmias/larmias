<?php

declare(strict_types=1);

namespace Larmias\Client\WebSocket;

use Larmias\Contracts\ProtocolInterface;
use RuntimeException;
use function strlen;
use function ord;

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
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if (strlen($data) < 10) {
                return 0;
            }
            $payloadLen = unpack('J', substr($data, 2, 8))[1];
            $offset = 10;
        }

        $masked = ($secondByte & 0x80) !== 0;
        if ($masked) {
            $offset += 4;
        }

        $totalLength = $offset + $payloadLen;
        if (strlen($data) < $totalLength) {
            return 0;
        }

        return $totalLength;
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
        return Frame::decode($data);
    }
}
