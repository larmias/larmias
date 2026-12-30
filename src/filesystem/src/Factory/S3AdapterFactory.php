<?php

declare(strict_types=1);

namespace Larmias\FileSystem\Factory;

use Aws\Handler\GuzzleV6\GuzzleHandler;
use Aws\S3\S3Client;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Larmias\Contracts\Client\Http\ClientFactoryInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use Larmias\Guzzle\Handler\CoroutineHandler;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use League\Flysystem\FilesystemAdapter;

class S3AdapterFactory implements AdapterFactoryInterface
{
    /**
     * @param ContainerInterface $container
     */
    public function __construct(protected ContainerInterface $container)
    {
    }

    public function make(array $options): FilesystemAdapter
    {
        $config = [];
        $coroutine = $this->container->has(CoroutineInterface::class) ? $this->container->get(CoroutineInterface::class) : null;
        if (($coroutine?->isCoroutine() ?? false) && $this->container->has(ClientFactoryInterface::class)) {
            /** @var callable $coHandler */
            $coHandler = $this->container->make(CoroutineHandler::class);
            $config = [
                'handler' => HandlerStack::create($coHandler),
            ];
        }
        $handler = new GuzzleHandler(new Client($config));
        $options = array_merge($options, ['http_handler' => $handler]);
        $client = new S3Client($options);
        return new AwsS3V3Adapter($client, $options['bucket_name'], '');
    }
}