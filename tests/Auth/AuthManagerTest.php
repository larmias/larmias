<?php

declare(strict_types=1);

namespace LarmiasTest\Auth;

use InvalidArgumentException;
use Larmias\Auth\Authentication\Authentication;
use Larmias\Auth\AuthManager;
use Larmias\Auth\Guard\SessionGuard;
use Larmias\Auth\Guard\TokenGuard;
use Larmias\Config\Config;
use Larmias\Contracts\Auth\AuthenticationInterface;
use Larmias\Contracts\Auth\GuardInterface;
use Larmias\Contracts\Auth\IdentityInterface;
use Larmias\Contracts\Auth\IdentityRepositoryInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\SessionInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class AuthManagerTest extends TestCase
{
    public function testDefaultConfigIsPreservedWhenConfigIsEmpty(): void
    {
        $manager = $this->makeManager(new Config([]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Auth guard [web] is missing repository configuration.');

        $manager->guard();
    }

    public function testConfiguredGuardIsResolvedAndCached(): void
    {
        $guard = $this->createMock(GuardInterface::class);
        $guard->expects($this->once())->method('setAuthName')->with('api');
        $manager = $this->makeManager($this->config(), $guard);

        $this->assertSame($guard, $manager->guard('api'));
        $this->assertSame($guard, $manager->guard('api'));
    }

    public function testUnknownGuardThrows(): void
    {
        $manager = $this->makeManager($this->config());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Auth guard [missing] is missing driver configuration.');

        $manager->guard('missing');
    }

    public function testSessionGuardLoginAndLogout(): void
    {
        $session = $this->createMock(SessionInterface::class);
        $session->expects($this->once())->method('set')->with('web', 'identity-1')->willReturn(true);
        $session->expects($this->once())->method('delete')->with('web')->willReturn(true);

        $guard = $this->makeGuard(SessionGuard::class);
        $guard->setAuthName('web');
        $guard->initialize($session);

        $identity = $this->createMock(IdentityInterface::class);
        $identity->method('getId')->willReturn('identity-1');

        $this->assertTrue($guard->login($identity));
        $this->assertSame($identity, $guard->user());
        $this->assertTrue($guard->logout());
        $this->assertNull($guard->user());
    }

    public function testTokenGuardLoginAndLogout(): void
    {
        $guard = $this->makeGuard(TokenGuard::class);
        $identity = $this->createMock(IdentityInterface::class);

        $this->assertTrue($guard->login($identity));
        $this->assertSame($identity, $guard->user());
        $this->assertTrue($guard->logout());
        $this->assertNull($guard->user());
    }

    private function makeGuard(string $class): GuardInterface
    {
        return new $class(
            $this->createMock(ContainerInterface::class),
            $this->createMock(IdentityRepositoryInterface::class),
            $this->createMock(AuthenticationInterface::class)
        );
    }

    private function makeManager(Config $config, ?GuardInterface $guard = null): AuthManager
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturnCallback(function (string $abstract) use ($guard) {
            return match ($abstract) {
                SessionGuard::class, TokenGuard::class => $guard ?? $this->makeGuard(TokenGuard::class),
                default => new DummyRepository(),
            };
        });

        return new AuthManager($container, $config);
    }

    private function config(): Config
    {
        return new Config(['auth' => [
            'default' => 'api',
            'guards' => [
                'api' => [
                    'driver' => TokenGuard::class,
                    'repository' => DummyRepository::class,
                    'authentication' => DummyAuthentication::class,
                ],
            ],
        ]]);
    }
}

class DummyRepository implements IdentityRepositoryInterface
{
    public function findIdentity(mixed $parameter): ?IdentityInterface
    {
        return null;
    }
}

class DummyAuthentication extends Authentication
{
    public function getCredentials(mixed $parameter): mixed
    {
        return $parameter;
    }
}
