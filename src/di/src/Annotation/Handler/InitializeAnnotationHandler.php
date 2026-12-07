<?php

declare(strict_types=1);

namespace Larmias\Di\Annotation\Handler;

use Larmias\Contracts\Annotation\AnnotationHandlerInterface;
use Larmias\Contracts\ContainerInterface;

class InitializeAnnotationHandler implements AnnotationHandlerInterface
{
    /**
     * @var array
     */
    protected static array $data = [];

    /**
     * @param ContainerInterface $container
     */
    public function __construct(protected ContainerInterface $container)
    {
        $this->container->resolving(
            function ($object) {
                $class = get_class($object);
                if (!isset(static::$data[$class])) {
                    return;
                }

                foreach (static::$data[$class] as $item) {
                    $this->container->invoke([$object, $item['method']]);
                }
            },
            priority: 998
        );
    }

    /**
     * @param array $param
     * @return void
     */
    public function collect(array $param): void
    {
        static::$data[$param['class']][] = [
            'method' => $param['method'],
        ];
    }

    /**
     * @return void
     */
    public function handle(): void
    {
    }
}