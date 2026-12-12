<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Workflow\Probe;

use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Workflow\Nodes\JoinNode;
use Larmias\Ai\Workflow\Nodes\ParallelNode;
use Larmias\Ai\Workflow\Workflow;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use Larmias\Engine\Coroutine\ChannelFactory;
use Larmias\Engine\Swoole\Coroutine;
use Larmias\Engine\Swoole\Coroutine\Channel;
use Larmias\Engine\Swoole\Timer;
use Larmias\Engine\WorkerMan\Coroutine as WorkerManCoroutine;
use Larmias\Engine\WorkerMan\Coroutine\Channel as WorkerManChannel;
use Larmias\Engine\WorkerMan\Timer as WorkerManTimer;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Events\ParallelEvent;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use RuntimeException;
use Swoole\Coroutine\Scheduler;
use Throwable;
use Workerman\Events\Fiber;
use Workerman\Worker;

use function dirname;
use function is_array;
use function json_encode;
use function microtime;
use function uniqid;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * 真实引擎协程并发探针：两个分支各休眠 200ms，重叠执行即证明并发生效。
 *
 * 用法：php tests/Ai/Workflow/engine_parallel_probe.php swoole|workerman
 */
final class ProbeFork extends ParallelEvent
{
}

final class ProbeA implements Event
{
}

final class ProbeB implements Event
{
}

trait TimesBranch
{
    protected function timed(string $label): StopEvent
    {
        $start = microtime(true);

        ApplicationContext::getContainer()
            ->get(TimerInterface::class)
            ->sleep(0.2);

        return new StopEvent([
            'label' => $label,
            'start' => $start,
            'end' => microtime(true),
        ]);
    }
}

final class ProbeANode extends Node
{
    use TimesBranch;

    public function __invoke(ProbeA $event, WorkflowState $state): StopEvent
    {
        return $this->timed('a');
    }
}

final class ProbeBNode extends Node
{
    use TimesBranch;

    public function __invoke(ProbeB $event, WorkflowState $state): StopEvent
    {
        return $this->timed('b');
    }
}

final class ProbeForkNode extends ParallelNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): ProbeFork
    {
        return $this->fork(ProbeFork::class, [
            'a' => new ProbeA(),
            'b' => new ProbeB(),
        ]);
    }
}

final class ProbeJoinNode extends JoinNode
{
    public function __invoke(ProbeFork $event, WorkflowState $state): StopEvent
    {
        return new StopEvent($this->join($event, $state));
    }
}

final class ProbeWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new ProbeForkNode(),
            new ProbeANode(),
            new ProbeBNode(),
            new ProbeJoinNode(),
        ];
    }
}

/**
 * @return array{0: WorkflowManager, 1: CoroutineInterface}
 */
function boot(string $engine): array
{
    $config = new Config(['ai' => ['workflow' => [
        'persistence' => 'memory',
        'definitions' => [
            'probe' => [
                'class' => ProbeWorkflow::class,
                'branch_runner' => 'engine',
            ],
        ],
        'stores' => [
            'memory' => ['driver' => 'memory'],
        ],
    ]]]);

    $container = new Container();
    $container->bind(ConfigInterface::class, $config);

    $channels = new ChannelFactory();

    if ($engine === 'swoole') {
        if (! extension_loaded('swoole')) {
            throw new RuntimeException('The swoole extension is not available.');
        }

        $container->bind(TimerInterface::class, new Timer());
        $coroutine = new Coroutine();
        $channels::setDriver(Channel::class);
    } elseif ($engine === 'workerman') {
        Worker::$eventLoopClass = Fiber::class;

        $container->bind(TimerInterface::class, new WorkerManTimer());
        $coroutine = new WorkerManCoroutine();
        $channels::setDriver(WorkerManChannel::class);
    } else {
        throw new RuntimeException('Unsupported engine: ' . $engine);
    }

    $container->bind(CoroutineInterface::class, $coroutine);
    $container->bind(ChannelFactoryInterface::class, $channels);

    ApplicationContext::setContainer($container);

    $manager = new WorkflowManager(
        $container,
        $config,
        new PersistenceFactory($container, $config)
    );

    return [$manager, $coroutine];
}

/**
 * @param array<string, mixed> $branches
 * @return array<string, mixed>
 */
function report(string $engine, ?WorkflowState $state, ?Throwable $error, float $elapsed, array $branches): array
{
    $a = is_array($branches['a'] ?? null) ? $branches['a'] : [];
    $b = is_array($branches['b'] ?? null) ? $branches['b'] : [];

    $overlap = isset($a['start'], $a['end'], $b['start'], $b['end'])
        && $a['start'] < $b['end']
        && $b['start'] < $a['end'];

    return [
        'engine' => $engine,
        'overlap' => $overlap,
        'elapsed' => $elapsed,
        'status' => $state?->getStatus()->value,
        'branches' => $branches,
        'error' => $error?->getMessage(),
    ];
}

function finish(string $engine, ?WorkflowState $state, ?Throwable $error, float $started): void
{
    $branches = $state?->get('branches', []);
    $result = report(
        $engine,
        $state,
        $error,
        microtime(true) - $started,
        is_array($branches) ? $branches : []
    );

    echo 'PROBE_RESULT: ' . json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . PHP_EOL;
}

$engine = $argv[1] ?? '';

try {
    [$manager, $coroutine] = boot($engine);
    $state = null;
    $error = null;
    $started = microtime(true);

    if ($engine === 'swoole') {
        $scheduler = new Scheduler();
        $scheduler->add(static function () use ($manager, &$state, &$error): void {
            try {
                $state = $manager->make('probe', 'probe-swoole-' . uniqid())->start();
            } catch (Throwable $e) {
                $error = $e;
            }
        });
        $scheduler->start();

        finish($engine, $state, $error, $started);
    } else {
        $argv = $_SERVER['argv'] = [(string) ($_SERVER['argv'][0] ?? __FILE__)];
        $argc = $_SERVER['argc'] = 1;
        $GLOBALS['argv'] = $argv;
        $GLOBALS['argc'] = $argc;

        $worker = new Worker();
        $worker->onWorkerStart = static function () use ($engine, $manager, $started, &$state, &$error): void {
            try {
                $state = $manager->make('probe', 'probe-workerman-' . uniqid())->start();
            } catch (Throwable $e) {
                $error = $e;
            } finally {
                finish($engine, $state, $error, $started);
                Worker::stopAll();
            }
        };

        Worker::runAll();
    }
} catch (Throwable $e) {
    finish($engine, null, $e, microtime(true));
}
