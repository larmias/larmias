<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Stub;

use Larmias\Ai\Bot\Contracts\TransportFactoryInterface;
use Larmias\Ai\Bot\Contracts\TransportInterface;

class FakeTransportFactory implements TransportFactoryInterface
{
    /** @var array<int, FakeTransport> */
    public array $transports = [];

    public function make(array $config = []): TransportInterface
    {
        $transport = new FakeTransport();
        $this->transports[] = $transport;

        return $transport;
    }
}
