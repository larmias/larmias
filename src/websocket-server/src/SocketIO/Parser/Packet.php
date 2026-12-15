<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO\Parser;

use JsonException;

use function array_is_list;
use function ctype_digit;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function sprintf;
use function str_contains;
use function strlen;
use function substr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

class Packet
{
    /**
     * Socket.io packet type `connect`.
     */
    public const OPEN = 0;

    /**
     * Socket.io packet type `disconnect`.
     */
    public const CLOSE = 1;

    /**
     * Socket.io packet type `event`.
     */
    public const EVENT = 2;

    /**
     * Socket.io packet type `ack`.
     */
    public const ACK = 3;

    /**
     * Socket.io packet type `connect_error`.
     */
    public const CONNECT_ERROR = 4;

    /**
     * Socket.io packet type 'binary event'.
     */
    public const BINARY_EVENT = 5;

    /**
     * Socket.io packet type `binary ack`. For acks with binary arguments.
     */
    public const BINARY_ACK = 6;

    public int $type;

    public string $nsp = '/';

    public mixed $data = null;

    public ?int $id = null;

    public function __construct(int $type)
    {
        $this->type = $type;
    }

    public static function create(int $type, array $decoded = []): static
    {
        $new = new static($type);
        $new->id = $decoded['id'] ?? null;
        if (isset($decoded['nsp'])) {
            $new->nsp = $decoded['nsp'] ?: '/';
        } else {
            $new->nsp = '/';
        }
        $new->data = $decoded['data'] ?? null;
        return $new;
    }

    public function toString(): string
    {
        $str = '' . $this->type;
        if ($this->nsp && $this->nsp !== '/') {
            $str .= $this->nsp . ',';
        }

        if ($this->id !== null) {
            $str .= $this->id;
        }

        if ($this->data !== null) {
            $str .= json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return $str;
    }

    public static function fromString(string $str): Packet
    {
        if ($str === '') {
            throw new ProtocolException('Empty socket.io packet.');
        }

        $typeChar = $str[0];
        if (! ctype_digit($typeChar)) {
            throw new ProtocolException('Invalid socket.io packet type.');
        }

        $type = (int) $typeChar;
        if ($type < self::OPEN || $type > self::BINARY_ACK) {
            throw new ProtocolException(sprintf('Invalid socket.io packet type: %d.', $type));
        }

        if ($type === self::BINARY_EVENT || $type === self::BINARY_ACK) {
            throw new ProtocolException('Binary socket.io packets are not supported.');
        }

        $packet = new static($type);
        $length = strlen($str);
        $i = 1;

        // look up namespace (if any)
        if ($i < $length && $str[$i] === '/') {
            $nsp = '';
            while ($i < $length) {
                $char = $str[$i];
                if ($char === ',') {
                    break;
                }
                $nsp .= $char;
                ++$i;
            }

            if (str_contains($nsp, '[') || str_contains($nsp, '{') || str_contains($nsp, '"')) {
                throw new ProtocolException('Invalid socket.io namespace.');
            }

            $packet->nsp = $nsp === '' ? '/' : $nsp;
            if ($i < $length && $str[$i] === ',') {
                ++$i;
            }
        } else {
            $packet->nsp = '/';
        }

        // look up id
        if ($i < $length && ctype_digit($str[$i])) {
            if (! in_array($type, [self::EVENT, self::ACK], true)) {
                throw new ProtocolException('Socket.io packet type does not allow an id.');
            }

            $id = '';
            while ($i < $length && ctype_digit($str[$i])) {
                $id .= $str[$i];
                ++$i;
            }
            $packet->id = (int) $id;
        }

        // look up json data
        if ($i < $length) {
            $payload = substr($str, $i);
            if ($payload !== '') {
                try {
                    $packet->data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    throw new ProtocolException('Invalid socket.io packet payload: ' . $e->getMessage(), 0, $e);
                }
            }
        }

        self::validate($packet);

        return $packet;
    }

    protected static function validate(Packet $packet): void
    {
        switch ($packet->type) {
            case self::EVENT:
                if (! is_array($packet->data) || ! array_is_list($packet->data) || $packet->data === []) {
                    throw new ProtocolException('Invalid socket.io event payload.');
                }
                if (! isset($packet->data[0]) || ! is_string($packet->data[0]) || $packet->data[0] === '') {
                    throw new ProtocolException('Invalid socket.io event name.');
                }
                break;
            case self::ACK:
                if ($packet->id === null) {
                    throw new ProtocolException('Socket.io ack packet requires an id.');
                }
                if ($packet->data === null) {
                    $packet->data = [];
                } elseif (! is_array($packet->data) || ! array_is_list($packet->data)) {
                    throw new ProtocolException('Invalid socket.io ack payload.');
                }
                break;
            default:
                break;
        }
    }
}
