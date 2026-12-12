<?php

declare(strict_types=1);

namespace LarmiasTest\Engine;

use Larmias\Engine\EngineConfig;
use Larmias\Engine\WorkerConfig;
use Larmias\Testing\Engine;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class EngineConfigTest extends TestCase
{
    public function testSupportedEngines(): void
    {
        self::assertSame(['swoole', 'workerman'], Engine::engines());
    }

    public function testExplicitEngineName(): void
    {
        $engine = getenv('LARMIAS_TEST_ENGINE');
        if ($engine === false || $engine === '') {
            self::assertContains(Engine::name(), Engine::engines());
            return;
        }
        self::assertSame($engine, Engine::name());
    }

    public function testBuildRequiresDriver(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Engine driver not set');

        EngineConfig::build();
    }

    public function testBuildHydratesConfig(): void
    {
        $callback = static fn () => null;
        $workerConfig = WorkerConfig::build(['name' => 'queue']);

        $config = EngineConfig::build([
            'driver' => TestDriver::class,
            'workers' => [
                $workerConfig,
                ['name' => 'http', 'port' => '9501'],
            ],
            'settings' => ['mode' => 1],
            'callbacks' => ['beforeStart' => $callback],
        ]);

        self::assertSame(TestDriver::class, $config->getDriver());
        self::assertSame(['mode' => 1], $config->getSettings());
        self::assertSame(['beforeStart' => $callback], $config->getCallbacks());

        $workers = $config->getWorkers();
        self::assertCount(2, $workers);
        self::assertSame($workerConfig, $workers[0]);
        self::assertSame('http', $workers[1]->getName());
        self::assertSame(9501, $workers[1]->getPort());
    }
}
