<?php

declare(strict_types=1);

namespace Larmias\Trace;

use Larmias\Contracts\ContainerInterface;
use Larmias\Trace\Contracts\CollectorInterface;
use Larmias\Trace\Contracts\OutputInterface;
use Larmias\Trace\Contracts\TraceInterface;
use RuntimeException;

class Trace implements TraceInterface
{
    /**
     * @var CollectorInterface[]
     */
    protected array $collectors = [];

    /**
     * @var string|null
     */
    protected ?string $title = null;

    /**
     * @var bool
     */
    protected bool $enabled = true;

    /**
     * @param ContainerInterface $container
     * @param array $config
     */
    public function __construct(protected ContainerInterface $container, protected array $config = [])
    {
    }

    public function enabled(bool $enabled): TraceInterface
    {
        $this->enabled = $enabled;

        return $this;
    }

    /**
     * @param string|null $outputDefault
     * @return void
     */
    public function output(?string $outputDefault = null): void
    {
        if (!$this->enabled) {
            return;
        }

        $output = $this->getOutput($outputDefault);
        $collectors = $this->getAllCollector();
        $outputData = ['title' => $this->getTitle(), 'tabs' => []];
        foreach ($collectors as $collector) {
            $messages = $collector->messages();
            if (!empty($messages)) {
                $outputData['tabs'][$collector->getText()] = $messages;
            }
        }

        $output->output($outputData);
    }

    /**
     * @param string|null $outputDefault
     * @return OutputInterface
     */
    public function getOutput(?string $outputDefault = null): OutputInterface
    {
        $outputDefault = $outputDefault ?: $this->config['output_default'];
        $outputHandlerConfig = $this->config['output'][$outputDefault] ?? null;
        if (!$outputHandlerConfig) {
            throw new RuntimeException('output not exists:' . $outputDefault);
        }

        /** @var OutputInterface $outputHandler */
        return $this->container->make($outputHandlerConfig['handler'], ['config' => $outputHandlerConfig]);
    }

    /**
     * 获取指定收集器
     * @param string $name
     * @return CollectorInterface
     */
    public function getCollector(string $name): CollectorInterface
    {
        if (!isset($this->collectors[$name])) {
            if (!isset($this->config['collectors'][$name])) {
                throw new RuntimeException('collectors not exists:' . $name);
            }
            $this->collectors[$name] = $this->container->make($this->config['collectors'][$name], ['batchId' => $this->config['batch_id']], true);
        }
        return $this->collectors[$name];
    }

    /**
     * @return string
     */
    public function getTitle(): string
    {
        return is_null($this->title) ? sprintf('[%s]%s', date('Y-m-d H:i:s'), $this->config['batch_id']) : $this->title;
    }

    /**
     * @param string|null $title
     * @return TraceInterface
     */
    public function setTitle(?string $title = null): TraceInterface
    {
        $this->title = $title;
        return $this;
    }

    /**
     * 判断收集器是否存在
     * @param string $name
     * @return bool
     */
    public function hasCollector(string $name): bool
    {
        return isset($this->config['collectors'][$name]);
    }

    /**
     * 重置收集器
     * @param string $name
     * @return TraceInterface
     */
    public function resetCollector(string $name): TraceInterface
    {
        unset($this->collectors[$name]);
        return $this;
    }

    /**
     * 重置全部收集器
     * @return TraceInterface
     */
    public function resetAllCollector(): TraceInterface
    {
        $this->collectors = [];
        return $this;
    }

    /**
     * 获取全部收集器
     * @return CollectorInterface[]
     */
    public function getAllCollector(): array
    {
        return $this->collectors;
    }
}