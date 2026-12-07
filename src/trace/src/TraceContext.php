<?php

declare(strict_types=1);

namespace Larmias\Trace;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Trace\Contracts\CollectorInterface;
use Larmias\Trace\Contracts\TraceContextInterface;
use Larmias\Trace\Contracts\TraceInterface;

class TraceContext implements TraceContextInterface
{
    /**
     * @var string
     */
    public const BATCH_ID = 'trace.batch_id';

    /**
     * @param ContainerInterface $container
     * @param ContextInterface $context
     * @param ConfigInterface $config
     */
    public function __construct(protected ContainerInterface $container, protected ContextInterface $context, protected ConfigInterface $config)
    {
    }

    public function enabled(bool $enabled): TraceInterface
    {
        return $this->getTrace()->enabled($enabled);
    }

    /**
     * @return string|null
     */
    public function getBatchId(): ?string
    {
        return $this->context->get(self::BATCH_ID);
    }

    /**
     * @param string|null $batchId
     * @return TraceContextInterface
     */
    public function setBatchId(?string $batchId = null): TraceContextInterface
    {
        if ($batchId === null) {
            $batchId = uniqid();
        }

        $this->context->set(self::BATCH_ID, $batchId);
        return $this;
    }

    /**
     * @param string|null $outputDefault
     * @return void
     */
    public function output(?string $outputDefault = null): void
    {
        $this->getTrace()->output($outputDefault);
    }

    /**
     * 获取指定收集器
     * @param string $name
     * @return CollectorInterface
     */
    public function getCollector(string $name): CollectorInterface
    {
        return $this->getTrace()->getCollector($name);
    }

    /**
     * 获取全部收集器
     * @return CollectorInterface[]
     */
    public function getAllCollector(): array
    {
        return $this->getTrace()->getAllCollector();
    }

    /**
     * @param int|null $cid
     * @return TraceInterface
     */
    public function getTrace(?int $cid = null): TraceInterface
    {
        return $this->context->remember(TraceInterface::class, function () {
            $this->setBatchId();
            $config = $this->config->get('trace', []);
            $config['batch_id'] = $this->getBatchId();
            return $this->container->make(TraceInterface::class, ['config' => $config], true);
        }, $cid);
    }

    public function getTitle(): string
    {
        return $this->getTrace()->getTitle();
    }

    public function setTitle(?string $title = null): TraceInterface
    {
        return $this->getTrace()->setTitle($title);
    }

    public function hasCollector(string $name): bool
    {
        return $this->getTrace()->hasCollector($name);
    }

    public function resetCollector(string $name): TraceInterface
    {
        return $this->getTrace()->resetCollector($name);
    }

    public function resetAllCollector(): TraceInterface
    {
        return $this->getTrace()->resetAllCollector();
    }
}