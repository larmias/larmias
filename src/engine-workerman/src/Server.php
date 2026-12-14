<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan;

use Larmias\Context\Context as FrameworkContext;
use Larmias\Engine\WorkerMan\Context as WorkerContext;
use function sprintf;

class Server extends EngineWorker
{
    /**
     * @var string
     */
    protected string $protocol = 'tcp';

    /**
     * 清理当前 worker 的请求上下文，避免非 Fiber 事件循环下跨消息泄漏
     * @return void
     */
    protected function clearContext(): void
    {
        /** @var WorkerContext $context */
        $context = FrameworkContext::getContext();
        $context->clear();
    }

    /**
     * @return string
     */
    public function getProtocol(): string
    {
        return $this->protocol;
    }

    /**
     * @return array
     */
    public function getMakeWorkerConfig(): array
    {
        $config = $this->getSettings();
        $config['listen'] = sprintf('%s://%s:%d', $this->protocol, $this->workerConfig->getHost(), $this->workerConfig->getPort());

        return $config;
    }
}