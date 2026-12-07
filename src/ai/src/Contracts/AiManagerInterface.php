<?php

declare(strict_types=1);

namespace Larmias\Ai\Contracts;

use Generator;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;

interface AiManagerInterface
{
    /**
     * 获取指定提供者实例.
     */
    public function provider(?string $name = null): AIProviderInterface;

    /**
     * 发送对话消息并返回助手回复.
     * @param array<Message>|Message|string $messages
     */
    public function chat(array|Message|string $messages, ?string $name = null): Message;

    /**
     * 以流式方式发送对话消息.
     * @param array<Message>|Message|string $messages
     */
    public function stream(array|Message|string $messages, ?string $name = null): Generator;

    /**
     * 获取 ai 配置.
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed;
}
