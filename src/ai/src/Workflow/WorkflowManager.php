<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow;

use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

use function bin2hex;
use function class_exists;
use function random_bytes;
use function sprintf;

/**
 * 工作流装配器：负责运行状态持久化、运行标识与事件注入。
 */
class WorkflowManager implements WorkflowManagerInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected PersistenceFactory $persistence,
    ) {
    }

    /**
     * @throws AiException
     */
    public function make(string $name, ?string $runId = null): Workflow
    {
        $settings = (array) $this->config->get('ai.workflow.definitions.' . $name, []);
        $class = (string) ($settings['class'] ?? $name);

        if (! class_exists($class)) {
            throw new AiException(sprintf('AI workflow [%s] is not configured: class [%s] does not exist.', $name, $class));
        }

        $workflow = $this->container->make($class, [], true);

        if (! $workflow instanceof Workflow) {
            throw new AiException(sprintf('AI workflow [%s] must extend %s.', $class, Workflow::class));
        }

        $workflow->setWorkflowId($runId ?: $this->resolveRunId($settings));
        $workflow->setPersistence($this->persistence->make(isset($settings['persistence']) ? (string) $settings['persistence'] : null));

        if ($this->container->has(EventDispatcherInterface::class)) {
            /** @var EventDispatcherInterface $dispatcher */
            $dispatcher = $this->container->get(EventDispatcherInterface::class);

            $workflow->setEventDispatcher($dispatcher);
        }

        return $workflow;
    }

    /**
     * 运行标识优先级：显式传入 > 配置的上下文字段 > 随机生成.
     * @param array<string, mixed> $settings
     */
    protected function resolveRunId(array $settings): string
    {
        $key = isset($settings['run']) ? (string) $settings['run'] : '';

        if ($key !== '' && $this->container->has(ContextInterface::class)) {
            /** @var ContextInterface $context */
            $context = $this->container->get(ContextInterface::class);
            $value = $context->get($key);

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return 'wf-' . bin2hex(random_bytes(8));
    }
}
