<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Contracts;

interface EncoderInterface
{
    public function encode(mixed $message): string;
}