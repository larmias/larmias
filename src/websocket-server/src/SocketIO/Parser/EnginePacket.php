<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO\Parser;

use function ctype_digit;
use function sprintf;
use function substr;

class EnginePacket
{
    /**
     * Engine.io packet type `open`.
     */
    public const OPEN = 0;

    /**
     * Engine.io packet type `close`.
     */
    public const CLOSE = 1;

    /**
     * Engine.io packet type `ping`.
     */
    public const PING = 2;

    /**
     * Engine.io packet type `pong`.
     */
    public const PONG = 3;

    /**
     * Engine.io packet type `message`.
     */
    public const MESSAGE = 4;

    /**
     * Engine.io packet type 'upgrade'.
     */
    public const UPGRADE = 5;

    /**
     * Engine.io packet type `noop`.
     */
    public const NOOP = 6;

    public int $type;

    public string $data = '';

    public function __construct(int $type, string $data = '')
    {
        $this->type = $type;
        $this->data = $data;
    }

    public static function open(string $payload): static
    {
        return new static(self::OPEN, $payload);
    }

    public static function close(): static
    {
        return new static(self::CLOSE);
    }

    public static function pong(string $payload = ''): static
    {
        return new static(self::PONG, $payload);
    }

    public static function ping(): static
    {
        return new static(self::PING);
    }

    public static function message(string $payload): static
    {
        return new static(self::MESSAGE, $payload);
    }

    public static function fromString(string $packet): static
    {
        if ($packet === '') {
            throw new ProtocolException('Empty engine.io packet.');
        }

        $type = $packet[0];
        if (! ctype_digit($type)) {
            throw new ProtocolException('Invalid engine.io packet type.');
        }

        $type = (int) $type;
        if ($type < self::OPEN || $type > self::NOOP) {
            throw new ProtocolException(sprintf('Invalid engine.io packet type: %d.', $type));
        }

        return new static($type, substr($packet, 1));
    }

    public function toString(): string
    {
        return $this->type . $this->data;
    }
}
