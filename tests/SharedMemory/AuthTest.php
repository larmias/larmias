<?php

declare(strict_types=1);

namespace LarmiasTest\SharedMemory;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\SharedMemory\Auth;
use Larmias\SharedMemory\Context;
use Larmias\SharedMemory\Exceptions\AuthenticateException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class AuthTest extends TestCase
{
    protected function setUp(): void
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('get')->willReturn(1);
        $context->method('has')->willReturn(true);
        Context::init($context);
    }

    public function testLoginWithoutPasswordAlwaysSucceeds(): void
    {
        $auth = new Auth($this->makeWorker(null));

        $this->assertTrue($auth->login(['anything']));
    }

    public function testLoginWithPassword(): void
    {
        $auth = new Auth($this->makeWorker('secret'));

        $this->assertTrue($auth->login(['secret']));
    }

    public function testLoginWithWrongPassword(): void
    {
        $auth = new Auth($this->makeWorker('secret'));

        $this->expectException(AuthenticateException::class);
        $auth->login(['wrong']);
    }

    public function testNumericPasswordSetting(): void
    {
        $auth = new Auth($this->makeWorker(123456));

        $this->assertTrue($auth->login(['123456']));
    }

    private function makeWorker(mixed $password): WorkerInterface
    {
        $worker = $this->createMock(WorkerInterface::class);
        $worker->method('getSettings')->willReturn($password);
        return $worker;
    }
}
