<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\Crontab\Contracts\SchedulerInterface;
use Larmias\Crontab\Crontab;
use Larmias\Crontab\Parser;
use Larmias\Crontab\Process\CrontabProcess;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplQueue;
use UnexpectedValueException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CrontabProcessTest extends TestCase
{
    public function testValidConfigIsAddedToScheduler(): void
    {
        $scheduler = new NullScheduler();
        $config = $this->makeConfig([
            'enable' => true,
            'crontab' => [new Crontab('* * * * *', static fn () => null, 'valid')],
        ]);

        new CrontabProcess($scheduler, new Parser(), $config);

        self::assertCount(1, $scheduler->added);
        self::assertSame('valid', $scheduler->added[0]->getName());
    }

    public function testNonCrontabItemIsRejected(): void
    {
        $config = $this->makeConfig([
            'enable' => true,
            'crontab' => [['rule' => '* * * * *']],
        ]);

        $this->expectException(UnexpectedValueException::class);
        new CrontabProcess(new NullScheduler(), new Parser(), $config);
    }

    public function testInvalidRuleIsRejected(): void
    {
        $config = $this->makeConfig([
            'enable' => true,
            'crontab' => [new Crontab('*/0 * * * *', static fn () => null, 'invalid')],
        ]);

        $this->expectException(InvalidArgumentException::class);
        new CrontabProcess(new NullScheduler(), new Parser(), $config);
    }

    public function testDisabledConfigSkipsScheduling(): void
    {
        $scheduler = new NullScheduler();
        $config = $this->makeConfig([
            'enable' => false,
            'crontab' => [new Crontab('* * * * *', static fn () => null, 'disabled')],
        ]);

        $process = new CrontabProcess($scheduler, new Parser(), $config);
        $process->onWorkerHandle(new NullWorker());

        self::assertSame(0, $scheduler->runs);
    }

    public function testSchedulerFailureIsIsolated(): void
    {
        $scheduler = new NullScheduler();
        $scheduler->throwOnRun = true;
        $config = $this->makeConfig([
            'enable' => true,
            'crontab' => [new Crontab('* * * * *', static fn () => null, 'throws')],
        ]);

        $process = new CrontabProcess($scheduler, new Parser(), $config);
        $process->onWorkerHandle(new NullWorker());

        self::assertSame(1, $scheduler->runs);
    }

    public function testEnabledConfigRunsScheduler(): void
    {
        $scheduler = new NullScheduler();
        $config = $this->makeConfig([
            'enable' => true,
            'crontab' => [new Crontab('* * * * *', static fn () => null, 'enabled')],
        ]);

        $process = new CrontabProcess($scheduler, new Parser(), $config);
        $process->onWorkerHandle(new NullWorker());

        self::assertSame(1, $scheduler->runs);
    }

    /**
     * @param array<string, mixed> $crontab
     */
    protected function makeConfig(array $crontab): ArrayConfig
    {
        return new ArrayConfig(['crontab' => $crontab]);
    }
}

class ArrayConfig implements ConfigInterface
{
    /**
     * @param array<string, mixed> $config
     */
    public function __construct(private array $config = [])
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function load(string $file, ?string $key = null): array
    {
        return [];
    }

    public function has(string $key): bool
    {
        return isset($this->config[$key]);
    }

    /**
     * @param array<string, mixed>|string $key
     * @return array<string, mixed>
     */
    public function set(array|string $key, mixed $value = null): array
    {
        return [];
    }

    public function get(?string $key = null, mixed $default = null): mixed
    {
        return $this->config[$key] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function push(string $key, mixed $value): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->config;
    }
}

class NullScheduler implements SchedulerInterface
{
    /**
     * @var Crontab[]
     */
    public array $added = [];

    public int $runs = 0;

    public bool $throwOnRun = false;

    public function add(Crontab $crontab): SchedulerInterface
    {
        $this->added[] = $crontab;
        return $this;
    }

    /**
     * @param Crontab[] $list
     */
    public function batch(array $list): SchedulerInterface
    {
        return $this;
    }

    public function run(): void
    {
        ++$this->runs;
        if ($this->throwOnRun) {
            throw new RuntimeException('scheduler failure');
        }
    }

    /**
     * @return SplQueue<Crontab>
     */
    public function schedule(): SplQueue
    {
        return new SplQueue();
    }
}

class NullWorker implements WorkerInterface
{
    public function getWorkerId(): int
    {
        return 0;
    }

    public function getName(): string
    {
        return 'test';
    }

    public function getSettings(?string $name, mixed $default = null): mixed
    {
        return $default;
    }
}
