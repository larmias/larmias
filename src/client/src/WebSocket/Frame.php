<?php

declare(strict_types=1);

namespace Larmias\Client\WebSocket;

use RuntimeException;
use function in_array;
use function intdiv;
use function str_repeat;

class Frame
{
    public const OPCODE_CONTINUATION = 0x0;
    public const OPCODE_TEXT = 0x1;
    public const OPCODE_BINARY = 0x2;
    public const OPCODE_CLOSE = 0x8;
    public const OPCODE_PING = 0x9;
    public const OPCODE_PONG = 0xA;

    protected bool $fin = true;
    protected int $rsv1 = 0;
    protected int $rsv2 = 0;
    protected int $rsv3 = 0;
    protected int $opcode = self::OPCODE_TEXT;
    protected bool $masked = false;
    protected string $payload = '';
    protected string $maskKey = '';

    public static function create(string $payload, int $opcode = self::OPCODE_TEXT, bool $fin = true, bool $masked = true): self
    {
        $frame = new self();
        $frame->setFin($fin);
        $frame->setOpcode($opcode);
        $frame->setMasked($masked);
        $frame->setPayload($payload);
        return $frame;
    }

    public static function text(string $data, bool $fin = true, bool $masked = true): self
    {
        return self::create($data, self::OPCODE_TEXT, $fin, $masked);
    }

    public static function binary(string $data, bool $fin = true, bool $masked = true): self
    {
        return self::create($data, self::OPCODE_BINARY, $fin, $masked);
    }

    public static function ping(string $data = '', bool $masked = true): self
    {
        return self::create($data, self::OPCODE_PING, true, $masked);
    }

    public static function pong(string $data = '', bool $masked = true): self
    {
        return self::create($data, self::OPCODE_PONG, true, $masked);
    }

    public static function close(int $code = 1000, string $reason = '', bool $masked = true): self
    {
        $payload = pack('n', $code) . $reason;
        return self::create($payload, self::OPCODE_CLOSE, true, $masked);
    }

    public function encode(): string
    {
        $this->assertControlFrameValid();

        $frame = '';

        $firstByte = ($this->fin ? 0x80 : 0x00);
        $firstByte |= ($this->rsv1 << 6);
        $firstByte |= ($this->rsv2 << 5);
        $firstByte |= ($this->rsv3 << 4);
        $firstByte |= $this->opcode;
        $frame .= chr($firstByte);

        $payloadLen = strlen($this->payload);
        $secondByte = $this->masked ? 0x80 : 0x00;

        if ($payloadLen <= 125) {
            $secondByte |= $payloadLen;
            $frame .= chr($secondByte);
        } elseif ($payloadLen <= 65535) {
            $secondByte |= 126;
            $frame .= chr($secondByte);
            $frame .= pack('n', $payloadLen);
        } else {
            $secondByte |= 127;
            $frame .= chr($secondByte);
            $frame .= pack('J', $payloadLen);
        }

        if ($this->masked) {
            $this->maskKey = $this->generateMaskKey();
            $frame .= $this->maskKey;
            $frame .= $this->applyMask($this->payload, $this->maskKey);
        } else {
            $frame .= $this->payload;
        }

        return $frame;
    }

    public static function decode(string $data): self
    {
        if (strlen($data) < 2) {
            throw new RuntimeException('Invalid WebSocket frame: too short');
        }

        $frame = new self();

        $firstByte = ord($data[0]);
        $frame->setFin(($firstByte & 0x80) !== 0);
        $frame->setRsv1(($firstByte & 0x40) >> 6);
        $frame->setRsv2(($firstByte & 0x20) >> 5);
        $frame->setRsv3(($firstByte & 0x10) >> 4);
        $frame->setOpcode($firstByte & 0x0F);

        $opcode = $frame->getOpcode();
        if (!in_array($opcode, [
            self::OPCODE_CONTINUATION,
            self::OPCODE_TEXT,
            self::OPCODE_BINARY,
            self::OPCODE_CLOSE,
            self::OPCODE_PING,
            self::OPCODE_PONG,
        ], true)) {
            throw new RuntimeException('Invalid WebSocket frame: unsupported opcode ' . $opcode);
        }

        $secondByte = ord($data[1]);
        $frame->setMasked(($secondByte & 0x80) !== 0);

        $payloadLen = $secondByte & 0x7F;
        $offset = 2;

        if ($payloadLen === 126) {
            if (strlen($data) < 4) {
                throw new RuntimeException('Invalid WebSocket frame: incomplete length');
            }
            $payloadLen = unpack('n', substr($data, 2, 2))[1];
            $offset = 4;
        } elseif ($payloadLen === 127) {
            if (strlen($data) < 10) {
                throw new RuntimeException('Invalid WebSocket frame: incomplete length');
            }
            // RFC 6455：64 位长度的最高位必须为 0
            if ((ord($data[2]) & 0x80) !== 0) {
                throw new RuntimeException('Invalid WebSocket frame: payload length exceeds 63 bits');
            }
            $payloadLen = unpack('J', substr($data, 2, 8))[1];
            $offset = 10;
        }

        if ($opcode >= 0x8 && (!$frame->isFin() || $payloadLen > 125)) {
            throw new RuntimeException('Invalid WebSocket frame: malformed control frame');
        }

        if ($frame->isMasked()) {
            if (strlen($data) < $offset + 4) {
                throw new RuntimeException('Invalid WebSocket frame: incomplete mask key');
            }
            $frame->setMaskKey(substr($data, $offset, 4));
            $offset += 4;
        }

        if (strlen($data) < $offset + $payloadLen) {
            throw new RuntimeException('Invalid WebSocket frame: incomplete payload');
        }

        $payload = substr($data, $offset, $payloadLen);
        if ($frame->isMasked()) {
            $payload = $frame->applyMask($payload, $frame->getMaskKey());
        }
        $frame->setPayload($payload);

        return $frame;
    }

    public function getLength(): int
    {
        $length = 2;
        $payloadLen = strlen($this->payload);

        if ($payloadLen > 125 && $payloadLen <= 65535) {
            $length += 2;
        } elseif ($payloadLen > 65535) {
            $length += 8;
        }

        if ($this->masked) {
            $length += 4;
        }

        $length += $payloadLen;

        return $length;
    }

    protected function generateMaskKey(): string
    {
        return random_bytes(4);
    }

    protected function applyMask(string $data, string $mask): string
    {
        $length = strlen($data);
        $maskLength = strlen($mask);
        if ($length === 0 || $maskLength === 0) {
            return $data;
        }

        // 整串按字节异或，避免逐字节循环
        return $data ^ substr(str_repeat($mask, intdiv($length, $maskLength) + 1), 0, $length);
    }

    /**
     * RFC 6455：控制帧不得分片，payload 不得超过 125 字节
     */
    private function assertControlFrameValid(): void
    {
        if ($this->opcode < 0x8) {
            return;
        }

        if (!$this->fin) {
            throw new RuntimeException('Control frames must not be fragmented');
        }

        if (strlen($this->payload) > 125) {
            throw new RuntimeException('Control frame payload must not exceed 125 bytes');
        }
    }

    public function isFin(): bool
    {
        return $this->fin;
    }

    public function setFin(bool $fin): self
    {
        $this->fin = $fin;
        return $this;
    }

    public function getRsv1(): int
    {
        return $this->rsv1;
    }

    public function setRsv1(int $rsv1): self
    {
        $this->rsv1 = $rsv1;
        return $this;
    }

    public function getRsv2(): int
    {
        return $this->rsv2;
    }

    public function setRsv2(int $rsv2): self
    {
        $this->rsv2 = $rsv2;
        return $this;
    }

    public function getRsv3(): int
    {
        return $this->rsv3;
    }

    public function setRsv3(int $rsv3): self
    {
        $this->rsv3 = $rsv3;
        return $this;
    }

    public function getOpcode(): int
    {
        return $this->opcode;
    }

    public function setOpcode(int $opcode): self
    {
        $this->opcode = $opcode;
        return $this;
    }

    public function isMasked(): bool
    {
        return $this->masked;
    }

    public function setMasked(bool $masked): self
    {
        $this->masked = $masked;
        return $this;
    }

    public function getPayload(): string
    {
        return $this->payload;
    }

    public function setPayload(string $payload): self
    {
        $this->payload = $payload;
        return $this;
    }

    public function getMaskKey(): string
    {
        return $this->maskKey;
    }

    public function setMaskKey(string $maskKey): self
    {
        $this->maskKey = $maskKey;
        return $this;
    }

    public function isText(): bool
    {
        return $this->opcode === self::OPCODE_TEXT;
    }

    public function isBinary(): bool
    {
        return $this->opcode === self::OPCODE_BINARY;
    }

    public function isClose(): bool
    {
        return $this->opcode === self::OPCODE_CLOSE;
    }

    public function isPing(): bool
    {
        return $this->opcode === self::OPCODE_PING;
    }

    public function isPong(): bool
    {
        return $this->opcode === self::OPCODE_PONG;
    }

    public function isControl(): bool
    {
        return $this->opcode >= 0x8;
    }

    public function getCloseCode(): int
    {
        if (!$this->isClose() || strlen($this->payload) < 2) {
            return 0;
        }
        return unpack('n', substr($this->payload, 0, 2))[1];
    }

    public function getCloseReason(): string
    {
        if (!$this->isClose() || strlen($this->payload) <= 2) {
            return '';
        }
        return substr($this->payload, 2);
    }
}
