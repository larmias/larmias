<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Codec\Protocol\TextProtocol;

class CustomProtocol extends TextProtocol
{
    protected string $eof = '|';
}
