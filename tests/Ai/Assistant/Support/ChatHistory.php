<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use NeuronAI\Chat\History\MessageStoreInterface;

/**
 * 把会话存储里的消息转成前端可直接渲染的历史记录。
 */
final class ChatHistory
{
    /**
     * @return array<int, array{role: string, content: string}>
     */
    public static function messages(MessageStoreInterface $store, string $thread): array
    {
        $messages = [];

        foreach ($store->loadAll($thread) as $message) {
            $content = $message->getContent();

            if ($content === null || $content === '') {
                continue;
            }

            $messages[] = [
                'role' => self::role($message->getRole()),
                'content' => $content,
            ];
        }

        return $messages;
    }

    private static function role(string $role): string
    {
        return match ($role) {
            'user' => 'user',
            'assistant', 'model' => 'assistant',
            default => 'tool',
        };
    }
}
