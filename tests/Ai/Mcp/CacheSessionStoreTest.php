<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Session\CacheSessionStore;
use Larmias\Ai\Mcp\Server\Session\McpSession;
use LarmiasTest\Ai\Mcp\Server\Fixtures\ArrayCache;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function time;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CacheSessionStoreTest extends TestCase
{
    public function testPutGetAndDelete(): void
    {
        $store = new CacheSessionStore(new ArrayCache(), 'test:mcp:', 60);
        $session = McpSession::create('2025-06-18');

        $store->put($session);

        $loaded = $store->get($session->id);

        $this->assertNotNull($loaded);
        $this->assertSame('2025-06-18', $loaded->protocolVersion);

        $store->delete($session->id);

        $this->assertNull($store->get($session->id));
    }

    public function testExpiredSessionIsRemoved(): void
    {
        $store = new CacheSessionStore(new ArrayCache(), 'test:mcp:', 10);
        $session = new McpSession('expired', '2025-06-18', true, time() - 100);

        $store->put($session);

        $this->assertNull($store->get('expired'));
    }
}
