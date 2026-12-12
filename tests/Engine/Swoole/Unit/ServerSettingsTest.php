<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Constants;
use Larmias\Engine\Contracts\WorkerConfigInterface;
use Larmias\Engine\Swoole\Server;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ServerSettingsTest extends TestCase
{
    public function testGetServerSettingsMapsOptions(): void
    {
        $server = $this->makeServer([
            Constants::OPTION_REUSE_PORT => true,
            Constants::OPTION_PACKAGE_MAX_LENGTH => 2048,
            Constants::OPTION_BACKLOG => 512,
            'swoole_heartbeat_check_interval' => 30,
            'other' => 'ignored',
        ]);

        $settings = $server->getServerSettings();
        self::assertSame(true, $settings['enable_reuse_port']);
        self::assertSame(2048, $settings['package_max_length']);
        self::assertSame(512, $settings['backlog']);
        self::assertSame(30, $settings['heartbeat_check_interval']);
        self::assertArrayNotHasKey('other', $settings);
        self::assertArrayNotHasKey('swoole_heartbeat_check_interval', $settings);
    }

    public function testGetServerSettingsSkipsUnsetOptions(): void
    {
        $server = $this->makeServer(['foo' => 'bar']);
        $settings = $server->getServerSettings();
        self::assertSame([], $settings);
    }

    public function testIsOpenHeartbeatCheckDefaultsFalse(): void
    {
        $server = $this->makeServer([]);
        self::assertFalse($server->isOpenHeartbeatCheck());

        $server = $this->makeServer(['open_heartbeat_check' => true]);
        self::assertTrue($server->isOpenHeartbeatCheck());
    }

    protected function makeServer(array $settings): Server
    {
        $workerConfig = $this->createMock(WorkerConfigInterface::class);
        $workerConfig->method('getSettings')->willReturn($settings);

        // 使用匿名子类暴露 getSettings
        return new class($workerConfig) extends Server {
            public function __construct(private WorkerConfigInterface $config)
            {
            }

            public function getSettings(?string $name = null, mixed $default = null): mixed
            {
                $settings = $this->config->getSettings();
                if ($name === null) {
                    return $settings;
                }
                return $settings[$name] ?? $default;
            }

            public function process(): void
            {
            }
        };
    }
}
