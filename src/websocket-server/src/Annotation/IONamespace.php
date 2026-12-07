<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Annotation;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class IONamespace
{
    public function __construct(public string $nsp = '/')
    {
    }
}