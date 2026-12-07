<?php

declare(strict_types=1);

namespace Larmias\JWTAuth;

use Larmias\Contracts\ContainerInterface;
use Larmias\JWTAuth\Contracts\JWTFactoryInterface;
use Larmias\JWTAuth\Contracts\JWTInterface;

class JWTFactory implements JWTFactoryInterface
{
    /** @var JWTInterface[] */
    protected array $jwt = [];

    public function __construct(protected ContainerInterface $container)
    {
    }

    public function get(string $scene = 'default'): JWTInterface
    {
        if (!isset($this->jwt[$scene])) {
            $this->jwt[$scene] = $this->container->make(JWTInterface::class, [], true);
            $this->jwt[$scene]->setScene($scene);
        }

        return $this->jwt[$scene];
    }
}