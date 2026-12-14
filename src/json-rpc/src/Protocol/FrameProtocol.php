<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Protocol;

use Larmias\Codec\Protocol\FrameProtocol as BaseFrameProtocol;
use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\JsonRpc\Contracts\ProtocolInterface;

use function strlen;

class FrameProtocol extends BaseFrameProtocol implements ProtocolInterface
{
    public function input(mixed $data): int
    {
        if (strlen($data) < self::HEADER_SIZE) {
            return 0;
        }

        $length = parent::input($data);
        if ($length < self::HEADER_SIZE) {
            throw new ProtocolException('Invalid frame length: ' . $length);
        }

        return $length;
    }
}
