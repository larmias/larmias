<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Contracts;

/**
 * 智能机器人管理器。
 */
interface BotManagerInterface
{
    /**
     * 获取默认或指定名称的机器人客户端。
     */
    public function client(?string $name = null): BotClientInterface;

    /**
     * 按名称装配机器人，可临时覆盖配置。
     *
     * @param array<string, mixed> $options
     */
    public function make(string $name, array $options = []): BotClientInterface;

    /**
     * 获取 ai.bot 配置。
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed;
}
