<?php

declare(strict_types=1);

namespace Larmias\Guzzle;

use Larmias\Contracts\Client\Http\ClientFactoryInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Larmias\Guzzle\Handler\CoroutineHandler;

class ClientFactory
{
    /**
     * @param ContainerInterface $container
     */
    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * @param array $config
     * @return Client
     */
    public function create(array $config = []): Client
    {
        $coroutine = $this->container->has(CoroutineInterface::class) ? $this->container->get(CoroutineInterface::class) : null;
        if (($coroutine?->isCoroutine() ?? false) && $this->container->has(ClientFactoryInterface::class)) {
            /** @var callable $coHandler */
            $coHandler = $this->container->make(CoroutineHandler::class);
            $stack = HandlerStack::create($coHandler);
            $config = array_replace(['handler' => $stack], $config);
        }

        return new Client($config);
    }
}