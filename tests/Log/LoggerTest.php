<?php

declare(strict_types=1);

namespace LarmiasTest\Log;

use InvalidArgumentException;
use Larmias\Collection\Arr;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Log\Channel;
use Larmias\Log\Contracts\FormatterInterface;
use Larmias\Log\Contracts\LoggerHandlerInterface;
use Larmias\Log\Events\LogWrite;
use Larmias\Log\LoggerManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Stringable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class LoggerTest extends TestCase
{
    public function testChannelIsConfiguredAndCached(): void
    {
        [$manager, $handler] = $this->makeManager($this->defaultConfig());

        $channel = $manager->channel('stdout');
        $this->assertInstanceOf(Channel::class, $channel);
        $this->assertSame($channel, $manager->channel('stdout'));
        $this->assertTrue($manager->channel()->record('hello', 'info'));
    }

    public function testLevelMethodsDelegateToChannel(): void
    {
        [$manager, $handler] = $this->makeManager($this->defaultConfig());
        $channel = $manager->channel('stdout');
        $handler->expects($this->exactly(4))->method('save');

        $manager->info('info');
        $manager->error('error');
        $manager->sql('select 1');
        $manager->log('notice', 'notice');
    }

    public function testLevelChannelsRouting(): void
    {
        $config = $this->defaultConfig();
        $config['logger']['level_channels']['error'] = 'file';
        [$manager, $handler] = $this->makeManager($config);
        $handler->expects($this->once())->method('save');

        $manager->error('error');
    }

    public function testUnknownChannelThrows(): void
    {
        [$manager, $handler] = $this->makeManager($this->defaultConfig());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Log channel [missing] is not configured.');

        $manager->channel('missing');
    }

    public function testUnknownHandlerThrows(): void
    {
        $config = $this->defaultConfig();
        $config['logger']['channels']['stdout']['handler'] = 'missing';
        [$manager, $handler] = $this->makeManager($config);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Log handler [missing] is not configured.');

        $manager->channel('stdout');
    }

    public function testChannelRespectsAllowLevel(): void
    {
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->expects($this->once())->method('format')->willReturn('formatted');
        $handler = $this->createMock(LoggerHandlerInterface::class);
        $handler->expects($this->once())->method('save')->with($this->callback(static function (array $logs) {
            return isset($logs['info'][0]['content']) && $logs['info'][0]['content'] === 'formatted';
        }));

        $channel = new Channel('test', [$handler], $formatter, ['info']);

        $this->assertTrue($channel->record('debug message', 'debug'));
        $this->assertTrue($channel->record('info message', 'info'));
    }

    public function testChannelDispatchesLogWriteEvent(): void
    {
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('format')->willReturn('formatted');
        $handler = $this->createMock(LoggerHandlerInterface::class);
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with($this->callback(static fn ($event) => $event instanceof LogWrite && $event->name === 'test'));

        (new Channel('test', [$handler], $formatter, [], $dispatcher))->record('hello', 'info');
    }

    public function testStringableMessageAndContextReplacement(): void
    {
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->expects($this->once())
            ->method('format')
            ->with($this->callback(static fn (Stringable $message) => (string) $message === 'hello'), 'test', 'info', ['name' => 'larmias'])
            ->willReturn('formatted');
        $handler = $this->createMock(LoggerHandlerInterface::class);

        (new Channel('test', [$handler], $formatter))->info(new class implements Stringable {
            public function __toString(): string
            {
                return 'hello';
            }
        }, ['name' => 'larmias']);
    }

    /**
     * @return array{0: LoggerManager, 1: LoggerHandlerInterface, 2: FormatterInterface}
     */
    private function makeManager(array $config): array
    {
        $handler = $this->createMock(LoggerHandlerInterface::class);
        $formatter = $this->createMock(FormatterInterface::class);
        $formatter->method('format')->willReturn('formatted');

        $configMock = $this->createMock(ConfigInterface::class);
        $configMock->method('get')->willReturnCallback(static function (?string $key, mixed $default = null) use ($config) {
            return Arr::get($config, $key ?? '', $default);
        });

        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturnCallback(static function (string $abstract) use ($handler, $formatter) {
            return match ($abstract) {
                'test.handler' => $handler,
                'test.formatter' => $formatter,
                default => null,
            };
        });

        return [new LoggerManager($container, $configMock), $handler, $formatter];
    }

    private function defaultConfig(): array
    {
        return [
            'logger' => [
                'default' => 'stdout',
                'level_channels' => [],
                'level' => [],
                'channels' => [
                    'stdout' => ['handler' => 'stdout', 'formatter' => 'default'],
                    'file' => ['handler' => 'file', 'formatter' => 'default'],
                ],
                'handlers' => [
                    'stdout' => ['handler' => 'test.handler'],
                    'file' => ['handler' => 'test.handler'],
                ],
                'formatters' => [
                    'default' => ['handler' => 'test.formatter'],
                ],
            ],
        ];
    }
}
