<?php

declare(strict_types=1);

namespace Larmias\Ai;

use Generator;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Contracts\ProviderFactoryInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\ConfigInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\AIProviderInterface;

use function array_values;
use function is_string;

class AiManager implements AiManagerInterface
{
    public function __construct(protected ConfigInterface $config, protected ProviderFactoryInterface $factory)
    {
    }

    /**
     * @throws AiException
     */
    public function provider(?string $name = null): AIProviderInterface
    {
        $name = $name ?: (string) $this->getConfig('default', '');

        if ($name === '') {
            throw new AiException('The default AI provider is not configured.');
        }

        return $this->factory->make($name);
    }

    /**
     * @param array<Message>|Message|string $messages
     */
    public function chat(array|Message|string $messages, ?string $name = null): Message
    {
        return $this->provider($name)->chat(...$this->normalize($messages))->message();
    }

    /**
     * @param array<Message>|Message|string $messages
     */
    public function stream(array|Message|string $messages, ?string $name = null): Generator
    {
        return yield from $this->provider($name)->stream(...$this->normalize($messages));
    }

    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        return $this->config->get($key === null ? 'ai' : 'ai.' . $key, $default);
    }

    /**
     * 统一为消息数组.
     * @param array<Message>|Message|string $messages
     * @return array<Message>
     */
    protected function normalize(array|Message|string $messages): array
    {
        if (is_string($messages)) {
            return [new UserMessage($messages)];
        }

        if ($messages instanceof Message) {
            return [$messages];
        }

        return array_values($messages);
    }
}
