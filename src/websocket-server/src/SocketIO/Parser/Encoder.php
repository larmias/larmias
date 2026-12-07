<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO\Parser;

use Larmias\WebSocketServer\Contracts\EncoderInterface;
use Larmias\WebSocketServer\Message\Event;

class Encoder implements EncoderInterface
{
    public function encode(mixed $message): string
    {
        if ($message instanceof Event) {
            $message = Packet::create(Packet::EVENT, [
                'data' => array_merge([$message->type], $message->data),
            ]);
        }

        if ($message instanceof Packet) {
            $message = EnginePacket::message($message->toString());
        }

        if ($message instanceof EnginePacket) {
            $message = $message->toString();
        }

        return $message;
    }
}