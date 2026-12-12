<?php

declare(strict_types=1);

namespace LarmiasTest\Ai;

use Larmias\Ai\AiManager;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Contracts\ProviderFactoryInterface;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Ai\Providers\AiServiceProvider;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class AiServiceProviderTest extends TestCase
{
    public function testContainerBindings(): void
    {
        $container = $this->container();

        $this->assertInstanceOf(AiManager::class, $container->get(AiManagerInterface::class));
        $this->assertInstanceOf(ProviderFactoryInterface::class, $container->get(ProviderFactoryInterface::class));
        $this->assertInstanceOf(HttpClientFactory::class, $container->get(HttpClientFactory::class));
    }

    public function testMcpManagerBinding(): void
    {
        $container = $this->container();

        $this->assertInstanceOf(McpManager::class, $container->get(McpManagerInterface::class));
    }

    public function testInterfaceAndClassShareInstance(): void
    {
        $container = $this->container();

        $this->assertSame(
            $container->get(AiManagerInterface::class),
            $container->get(AiManager::class)
        );
    }

    public function testManagerReadsConfig(): void
    {
        $container = $this->container();
        $manager = $container->get(AiManagerInterface::class);

        $this->assertSame('deepseek', $manager->getConfig('default'));
        $this->assertSame('deepseek-chat', $manager->getConfig('providers.deepseek.model'));
    }

    protected function container(): Container
    {
        $container = new Container();
        $container->bind(ConfigInterface::class, new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'deepseek' => [
                        'driver' => 'deepseek',
                        'key' => 'sk-test',
                        'model' => 'deepseek-chat',
                    ],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]));

        (new AiServiceProvider($container))->register();

        return $container;
    }
}
