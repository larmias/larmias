<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Server\Protocol\CancellationRegistry;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class CancellationRegistryTest extends TestCase
{
    public function testEarlyCancellationIsDeliveredToTheMatchingRequest(): void
    {
        $registry = new CancellationRegistry();

        $registry->cancel('req-1');

        $this->assertTrue($registry->token('req-1')->isCancelled());
        // 结束后的迟到取消不能留给复用同一 id 的下一个请求
        $registry->forget('req-1');
        $registry->cancel('req-1');

        $this->assertFalse($registry->token('req-1')->isCancelled());
    }

    public function testEarlyCancellationsAreBounded(): void
    {
        $registry = new CancellationRegistry();

        for ($i = 0; $i <= 300; ++$i) {
            $registry->cancel('req-' . $i);
        }

        // 最早的预建 token 被淘汰，最近的仍然生效
        $this->assertFalse($registry->token('req-0')->isCancelled());
        $this->assertTrue($registry->token('req-300')->isCancelled());
    }

    public function testCompletedKeysAreBounded(): void
    {
        $registry = new CancellationRegistry();

        for ($i = 0; $i <= 1024; ++$i) {
            $registry->forget('done-' . $i);
        }

        // 最早的完成记录被淘汰后，迟到取消会被当作新请求的预建取消
        $registry->cancel('done-0');
        $registry->cancel('done-1024');

        $this->assertTrue($registry->token('done-0')->isCancelled());
        $this->assertFalse($registry->token('done-1024')->isCancelled());
    }
}
