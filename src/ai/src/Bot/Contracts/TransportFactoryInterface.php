<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Contracts;

/**
 * 传输层工厂，用于按机器人配置创建通道。
 */
interface TransportFactoryInterface
{
    /**
     * @param array<string, mixed> $config 机器人配置
     */
    public function make(array $config = []): TransportInterface;
}
