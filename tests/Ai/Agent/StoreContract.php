<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;

/**
 * MessageStoreInterface 的通用契约，缓存与数据库实现共用。
 */
trait StoreContract
{
    public function testAppendAndLoad(): void
    {
        $store = $this->store();
        $user = new UserMessage('你好');
        $assistant = new AssistantMessage('你好，有什么可以帮你');

        $store->append('t1', $user);
        $store->append('t1', $assistant);

        $messages = $store->loadActive('t1');

        $this->assertCount(2, $messages);
        $this->assertSame($user->getId(), $messages[0]->getId());
        $this->assertSame('你好', $messages[0]->getContent());
        $this->assertSame('你好，有什么可以帮你', $messages[1]->getContent());
    }

    public function testAppendIsIdempotent(): void
    {
        $store = $this->store();
        $message = new UserMessage('只存一次');

        $store->append('t2', $message);
        $store->append('t2', $message);

        $this->assertCount(1, $store->loadAll('t2'));
    }

    public function testThreadsAreIsolated(): void
    {
        $store = $this->store();

        $store->append('a', new UserMessage('a'));
        $store->append('b', new UserMessage('b'));

        $this->assertCount(1, $store->loadAll('a'));
        $this->assertCount(1, $store->loadAll('b'));
    }

    public function testArchiveMovesMessagesOutOfActive(): void
    {
        $store = $this->store();

        foreach (['一', '二', '三'] as $text) {
            $store->append('t3', new UserMessage($text));
        }

        $store->archive('t3', 2);

        $active = $store->loadActive('t3');

        $this->assertCount(1, $active);
        $this->assertSame('三', $active[0]->getContent());
        $this->assertCount(3, $store->loadAll('t3'));
    }

    public function testArchiveIsClampedToThreadLength(): void
    {
        $store = $this->store();

        $store->append('t4', new UserMessage('唯一'));

        $store->archive('t4', 99);

        $this->assertCount(0, $store->loadActive('t4'));
        $this->assertCount(1, $store->loadAll('t4'));
    }

    public function testLoadAllWithLimitAndBefore(): void
    {
        $store = $this->store();
        $ids = [];

        foreach (['一', '二', '三'] as $text) {
            $message = new UserMessage($text);
            $ids[] = $message->getId();
            $store->append('t5', $message);
        }

        $limited = $store->loadAll('t5', 2);
        $this->assertCount(2, $limited);
        $this->assertSame('二', $limited[0]->getContent());

        $before = $store->loadAll('t5', null, $ids[2]);
        $this->assertCount(2, $before);
        $this->assertSame('一', $before[0]->getContent());
    }

    public function testClearRemovesThread(): void
    {
        $store = $this->store();

        $store->append('t6', new UserMessage('一'));
        $store->append('t6', new UserMessage('二'));
        $store->clear('t6');

        $this->assertCount(0, $store->loadAll('t6'));

        // 清理后仍可继续追加
        $store->append('t6', new UserMessage('三'));
        $this->assertCount(1, $store->loadAll('t6'));
    }

    public function testEmptyThreadReturnsNothing(): void
    {
        $store = $this->store();

        $this->assertSame([], $store->loadActive('missing'));
        $this->assertSame([], $store->loadAll('missing'));
    }

    abstract protected function store(): MessageStoreInterface;
}
