<?php

declare(strict_types=1);

namespace LarmiasTest\Engine;

use InvalidArgumentException;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\WorkerConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class WorkerConfigTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $config = WorkerConfig::build();

        self::assertSame('', $config->getName());
        self::assertNull($config->getHost());
        self::assertNull($config->getPort());
        self::assertSame(WorkerType::TCP_SERVER, $config->getType());
        self::assertSame([], $config->getSettings());
        self::assertSame([], $config->getCallbacks());
    }

    public function testBuildCastsAndStoresValues(): void
    {
        $callback = static fn () => null;

        $config = WorkerConfig::build([
            'name' => 'http',
            'host' => '127.0.0.1',
            'port' => '9501',
            'type' => (string) WorkerType::HTTP_SERVER,
            'settings' => ['worker_num' => 2],
            'callbacks' => ['onWorkerStart' => $callback],
        ]);

        self::assertSame('http', $config->getName());
        self::assertSame('127.0.0.1', $config->getHost());
        self::assertSame(9501, $config->getPort());
        self::assertSame(WorkerType::HTTP_SERVER, $config->getType());
        self::assertSame(['worker_num' => 2], $config->getSettings());
        self::assertSame(['onWorkerStart' => $callback], $config->getCallbacks());
    }

    public function testInvalidPortIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Worker port must be an integer');

        WorkerConfig::build(['port' => '9501abc']);
    }

    public function testOutOfRangePortIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Worker port must be between 1 and 65535');

        WorkerConfig::build(['port' => 70000]);
    }
}
