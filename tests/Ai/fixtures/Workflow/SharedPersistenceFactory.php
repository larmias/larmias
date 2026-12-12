<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Workflow\Persistence\PersistenceInterface;

/**
 * 多次装配共享同一个持久化实例，便于跨 make() 验证运行生命周期.
 */
final class SharedPersistenceFactory extends PersistenceFactory
{
    public function __construct(
        ContainerInterface $container,
        ConfigInterface $config,
        protected PersistenceInterface $shared,
    ) {
        parent::__construct($container, $config);
    }

    public function make(?string $name = null): PersistenceInterface
    {
        return $this->shared;
    }
}
