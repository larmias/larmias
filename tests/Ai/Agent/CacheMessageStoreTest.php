<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Closure;
use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CacheMessageStoreTest extends TestCase
{
    use StoreContract;

    public function testArchivedMessageExpiryLeavesNewerMessagesActive(): void
    {
        $cache = new Cache(new Memory(Container::getInstance(), ['prefix' => bin2hex(random_bytes(6))]));
        $shortLived = new CacheMessageStore($cache, ['ttl' => 1]);
        $store = new CacheMessageStore($cache, ['ttl' => 60]);
        $shortLived->append('thread', new UserMessage('old'));
        $store->archive('thread', 1);
        $message = new UserMessage('live');
        $store->append('thread', $message);
        sleep(1);

        self::assertCount(1, $store->loadAll('thread'));
        self::assertSame($message->getId(), $store->loadActive('thread')[0]->getId());
    }

    public function testClearWinsOverStaleWriterAndAFailedWriteCanBeRetried(): void
    {
        $driver = new class(Container::getInstance(), ['prefix' => bin2hex(random_bytes(5))]) extends Memory {
            public ?Closure $beforeCommit = null;

            public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
            {
                if ($this->beforeCommit !== null) {
                    $callback = $this->beforeCommit;
                    $this->beforeCommit = null;
                    $callback();
                }
                return parent::compareAndSwap($key, $expected, $replacement, $ttl);
            }
        };
        $store = new CacheMessageStore(new Cache($driver));
        $message = new UserMessage('text');
        $driver->beforeCommit = fn () => $store->clear('thread');
        $store->append('thread', $message);
        self::assertSame([], $store->loadAll('thread'));
        $driver->beforeCommit = static fn () => throw new RuntimeException('storage offline');
        try {
            $store->append('thread', $message);
            self::fail('A failed write must surface.');
        } catch (RuntimeException $e) {
            self::assertSame('storage offline', $e->getMessage());
        }
        self::assertSame([], $store->loadActive('thread'));
        $store->append('thread', $message);
        self::assertSame($message->getId(), $store->loadActive('thread')[0]->getId());
    }

    protected function store(): MessageStoreInterface
    {
        $container = Container::getInstance();
        $cache = new Cache(
            new Memory($container, ['prefix' => 'test:']),
            'memory',
            new EventDispatcher(new ListenerProvider())
        );

        return new CacheMessageStore($cache, ['prefix' => 'ai:test:', 'ttl' => 60]);
    }
}
