<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\BotClient;
use Larmias\Ai\Bot\BotManager;
use Larmias\Ai\Bot\Contracts\BotManagerInterface;
use Larmias\Ai\Bot\Contracts\TransportFactoryInterface;
use Larmias\Ai\Bot\Exceptions\BotException;
use Larmias\Ai\Bot\Transport\TransportFactory;
use Larmias\Ai\Providers\AiServiceProvider;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Bot\Stub\FakeTransportFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class BotManagerTest extends TestCase
{
    public function testClientIsBuiltFromConfigAndCached(): void
    {
        $factory = new FakeTransportFactory();
        $manager = new BotManager($this->config(), $factory);

        $client = $manager->client();

        self::assertInstanceOf(BotClient::class, $client);
        self::assertSame('bot-1', $client->getBotId());
        self::assertCount(1, $factory->transports);

        self::assertSame($client, $manager->client('wecom'));
        self::assertCount(1, $factory->transports);
    }

    public function testMakeWithOverridesOnCachedBotThrows(): void
    {
        $manager = new BotManager($this->config(), new FakeTransportFactory());

        $cached = $manager->client('wecom');
        self::assertSame('bot-1', $cached->getBotId());

        // 同一机器人只能有一条有效连接，临时配置会与已缓存连接互相踢下线
        $this->expectException(BotException::class);
        $manager->make('wecom', ['bot_id' => 'bot-2']);
    }

    public function testMakeWithOverridesWithoutCachedClientIsAllowed(): void
    {
        $manager = new BotManager($this->config(), new FakeTransportFactory());

        $custom = $manager->make('wecom', ['bot_id' => 'bot-2']);

        self::assertSame('bot-2', $custom->getBotId());
    }

    public function testUnknownBotThrows(): void
    {
        $manager = new BotManager($this->config(), new FakeTransportFactory());

        $this->expectException(BotException::class);
        $manager->client('unknown');
    }

    public function testMissingDefaultThrows(): void
    {
        $manager = new BotManager(new Config(['ai' => ['bot' => []]]), new FakeTransportFactory());

        $this->expectException(BotException::class);
        $manager->client();
    }

    public function testUnsupportedDriverThrows(): void
    {
        $manager = new BotManager(new Config([
            'ai' => [
                'bot' => [
                    'default' => 'x',
                    'bots' => [
                        'x' => ['driver' => 'slack', 'bot_id' => 'bot-1', 'secret' => 'secret-1'],
                    ],
                ],
            ],
        ]), new FakeTransportFactory());

        $this->expectException(BotException::class);
        $manager->client();
    }

    public function testMissingCredentialsThrows(): void
    {
        $manager = new BotManager(new Config([
            'ai' => [
                'bot' => [
                    'default' => 'wecom',
                    'bots' => [
                        'wecom' => ['bot_id' => 'bot-1'],
                    ],
                ],
            ],
        ]), new FakeTransportFactory());

        $this->expectException(BotException::class);
        $manager->client();
    }

    public function testGetConfigReadsBotSection(): void
    {
        $manager = new BotManager($this->config(), new FakeTransportFactory());

        self::assertSame('wecom', $manager->getConfig('default'));
        self::assertSame('bot-1', $manager->getConfig('bots.wecom.bot_id'));
        self::assertNull($manager->getConfig('missing'));
    }

    public function testDownloadConfigIsMergedIntoBotOptions(): void
    {
        $config = $this->config();
        $config->set('ai.bot.download.max_bytes', 12345);
        $config->set('ai.bot.download.allowed_hosts', ['files.example.com']);
        $manager = new BotManager($config, new FakeTransportFactory());

        $client = $manager->client();
        /** @var array<string, mixed> $options */
        $options = (new ReflectionProperty(BotClient::class, 'options'))->getValue($client);

        self::assertSame(12345, $options['download']['max_bytes']);
        self::assertSame(['files.example.com'], $options['download']['allowed_hosts']);
    }

    public function testContainerBindings(): void
    {
        $container = new Container();
        $container->bind(ConfigInterface::class, $this->config());

        (new AiServiceProvider($container))->register();

        self::assertInstanceOf(BotManager::class, $container->get(BotManagerInterface::class));
        self::assertInstanceOf(TransportFactory::class, $container->get(TransportFactoryInterface::class));
    }

    private function config(): Config
    {
        return new Config([
            'ai' => [
                'bot' => [
                    'default' => 'wecom',
                    'bots' => [
                        'wecom' => [
                            'driver' => 'wecom',
                            'bot_id' => 'bot-1',
                            'secret' => 'secret-1',
                        ],
                    ],
                ],
            ],
        ]);
    }
}
