<?php

declare(strict_types=1);

namespace LarmiasTest\JWT;

use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\DotEnvInterface;
use Larmias\Di\Container;
use Larmias\Env\DotEnv;
use Larmias\JWTAuth\Contracts\BlacklistInterface;
use Larmias\JWTAuth\Contracts\JWTInterface;
use Larmias\JWTAuth\Providers\JWTAuthServiceProvider;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\SimpleCache\CacheInterface;
use Psr\Http\Message\ServerRequestInterface;
use Closure;

class TestCase extends BaseTestCase
{
    protected ContainerInterface $container;
    private ContainerInterface $previousContainer;
    private ContainerInterface $previousApplicationContainer;

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        ApplicationContext::setContainer($this->previousApplicationContainer);
        parent::tearDown();
    }

    /**
     * @return void
     * @throws \Throwable
     */
    public function setUp(): void
    {
        if (!defined('LARMIAS_BASE_PATH')) {
            define('LARMIAS_BASE_PATH', dirname(__DIR__, 2) . '/src');
        }

        $this->previousContainer = Container::getInstance();
        $this->previousApplicationContainer = ApplicationContext::getContainer();
        Container::setInstance(new Container());
        ApplicationContext::setContainer(Container::getInstance());
        $container = ApplicationContext::getContainer();
        $this->container = $container;
        $container->bindIf(ContextInterface::class, new class implements ContextInterface {
            protected array $data = [];

            public function get(string $id, mixed $default = null, ?int $cid = null): mixed
            {
                return $this->data[$id] ?? $default;
            }

            public function set(string $id, mixed $value, ?int $cid = null): mixed
            {
                return $this->data[$id] = $value;
            }

            public function remember(string $id, Closure $closure, ?int $cid = null): mixed
            {
                if (!$this->has($id)) {
                    return $this->set($id, $closure());
                }

                return $this->get($id);
            }

            public function has(string $id, ?int $cid = null): bool
            {
                return isset($this->data[$id]);
            }

            public function destroy(string $id, ?int $cid = null): void
            {
                unset($this->data[$id]);
            }

            public function inCoroutine(): bool
            {
                return false;
            }

            public function inFiber(): bool
            {
                return false;
            }
        });
        $container->bindIf(DotEnvInterface::class, DotEnv::class);
        $container->bindIf(ConfigInterface::class, Config::class);
        $container->bindIf(CacheInterface::class, function (ContainerInterface $container) {
            return new Cache(new Memory($container));
        });
        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);
        $config->load(LARMIAS_BASE_PATH . '/jwt-auth/publish/jwt.php');
        $config->load(LARMIAS_BASE_PATH . '/cache/publish/cache.php');
        $config->set('jwt.secret', str_repeat('a', 32));
        $config->set('jwt.ttl', 3600);
        $config->set('jwt.refresh_ttl', 7200);
        $config->set('jwt.leeway', 0);
        $services = [
            JWTAuthServiceProvider::class,
        ];

        foreach ($services as $service) {
            $serviceProvider = new $service($container);
            $serviceProvider->register();
        }
    }

    public function getJWT(string $scene = 'default'): JWTInterface
    {
        return $this->container->get(JWTInterface::class)->setScene($scene);
    }

    public function getBlacklist(): BlacklistInterface
    {
        return $this->container->get(BlacklistInterface::class);
    }

    protected function getConfig(): ConfigInterface
    {
        return $this->container->get(ConfigInterface::class);
    }

    protected function setRequest(ServerRequestInterface $request): void
    {
        $this->container->get(ContextInterface::class)->set(ServerRequestInterface::class, $request);
    }
}
