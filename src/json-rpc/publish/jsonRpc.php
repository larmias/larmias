<?php

declare(strict_types=1);

use Larmias\JsonRpc\Protocol\FrameProtocol;

return [
    'host' => '127.0.0.1',
    'port' => 2000,
    'timeout' => 3,
    'recv_timeout' => 3,
    'max_package_size' => 2 * 1024 * 1024,
    'protocol' => FrameProtocol::class,
];
