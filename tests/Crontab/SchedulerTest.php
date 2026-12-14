<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use DateTimeZone;
use InvalidArgumentException;
use Larmias\Crontab\Contracts\ExecutorInterface;
use Larmias\Crontab\Contracts\ParserInterface;
use Larmias\Crontab\Crontab;
use Larmias\Crontab\Scheduler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function in_array;
use function time;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SchedulerTest extends TestCase
{
    public function testScheduleDeduplicatesOccurrences(): void
    {
        $base = time() + 100;
        $parser = new StubParser([$base, $base + 10]);
        $scheduler = new Scheduler($parser, new RecordingExecutor());
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'every-second'));

        self::assertSame(2, $scheduler->schedule()->count());
        self::assertSame(0, $scheduler->schedule()->count());
    }

    public function testScheduleCoalescesStaleOccurrences(): void
    {
        $now = time();
        $parser = new StubParser([$now - 10, $now - 5, $now + 5]);
        $scheduler = new Scheduler($parser, new RecordingExecutor());
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'stale'));

        $queue = $scheduler->schedule();
        // 过期 occurrence 合并为一次补跑，未来 occurrence 保持原定时间
        self::assertSame(2, $queue->count());
        self::assertGreaterThanOrEqual($now, $queue->dequeue()->getExecuteTime());
        self::assertSame($parser->times[2], $queue->dequeue()->getExecuteTime());
    }

    public function testScheduleSkipsDisabledTasks(): void
    {
        $parser = new StubParser([time() + 5]);
        $scheduler = new Scheduler($parser, new RecordingExecutor());
        $scheduler->add((new Crontab('* * * * * *', static fn () => null, 'disabled'))->setEnable(false));

        self::assertSame(0, $scheduler->schedule()->count());
    }

    public function testScheduleDoesNotMutateOriginalTask(): void
    {
        $crontab = new Crontab('* * * * * *', static fn () => null, 'clone');
        $scheduler = new Scheduler(new StubParser([time() + 5]), new RecordingExecutor());
        $scheduler->add($crontab);

        $scheduler->schedule();

        self::assertSame(0, $crontab->getExecuteTime());
    }

    public function testRunExecutesScheduledTasks(): void
    {
        $base = time() + 100;
        $executor = new RecordingExecutor();
        $scheduler = new Scheduler(new StubParser([$base, $base + 5]), $executor);
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'run'));

        $scheduler->run();

        self::assertCount(2, $executor->executed);
    }

    public function testRunIsThrottledToOncePerSecond(): void
    {
        $base = time() + 100;
        $executor = new RecordingExecutor();
        $scheduler = new Scheduler(new StubParser([$base, $base + 5]), $executor);
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'throttle'));

        $scheduler->run();
        $scheduler->run();

        self::assertCount(2, $executor->executed);
    }

    public function testParseFailureDoesNotBlockOtherTasks(): void
    {
        $base = time() + 100;
        $parser = new FailingParser([$base], ['bad-rule']);
        $scheduler = new Scheduler($parser, new RecordingExecutor());
        $scheduler->add(new Crontab('bad-rule', static fn () => null, 'bad'));
        $scheduler->add(new Crontab('good-rule', static fn () => null, 'good'));

        $queue = $scheduler->schedule();
        $scheduler->schedule();

        self::assertSame(1, $queue->count());
        self::assertSame('good', $queue->dequeue()->getName());
        self::assertSame(1, $parser->badCalls);
    }

    public function testExecuteFailureDoesNotBlockRemainingTasks(): void
    {
        $base = time() + 100;
        $executor = new ThrowingExecutor('boom');
        $scheduler = new Scheduler(new StubParser([$base]), $executor);
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'boom'));
        $scheduler->add(new Crontab('* * * * * *', static fn () => null, 'ok'));

        $scheduler->run();

        self::assertSame(['ok'], $executor->executedNames);
    }

    public function testBatchRejectsNonCrontabItem(): void
    {
        $scheduler = new Scheduler(new StubParser([]), new RecordingExecutor());

        $this->expectException(InvalidArgumentException::class);
        /* @phpstan-ignore-next-line 故意传入非 Crontab 项验证类型保护 */
        $scheduler->batch([['rule' => '* * * * *']]);
    }
}

class StubParser implements ParserInterface
{
    /**
     * @param int[] $times
     */
    public function __construct(public array $times = [])
    {
    }

    /**
     * @return int[]
     */
    public function parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array
    {
        return $this->times;
    }

    public function isValid(string $rule): bool
    {
        return true;
    }
}

class RecordingExecutor implements ExecutorInterface
{
    /**
     * @var Crontab[]
     */
    public array $executed = [];

    public function execute(Crontab $crontab): void
    {
        $this->executed[] = $crontab;
    }
}

class FailingParser implements ParserInterface
{
    public int $badCalls = 0;

    /**
     * @param int[] $times
     * @param string[] $failingRules
     */
    public function __construct(public array $times = [], public array $failingRules = [])
    {
    }

    /**
     * @return int[]
     */
    public function parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array
    {
        if (in_array($rule, $this->failingRules, true)) {
            ++$this->badCalls;
            throw new InvalidArgumentException('bad rule');
        }

        return $this->times;
    }

    public function isValid(string $rule): bool
    {
        return true;
    }
}

class ThrowingExecutor implements ExecutorInterface
{
    /**
     * @var string[]
     */
    public array $executedNames = [];

    public function __construct(private string $failName)
    {
    }

    public function execute(Crontab $crontab): void
    {
        if ($crontab->getName() === $this->failName) {
            throw new RuntimeException('boom');
        }

        $this->executedNames[] = $crontab->getName();
    }
}
