<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Contracts;

interface JWTFactoryInterface
{
    public function get(string $scene = 'default'): JWTInterface;
}