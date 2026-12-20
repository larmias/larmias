<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tests;

use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Providers\AiServiceProvider;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Cache\Providers\CacheServiceProvider;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Http\ResponseInterface;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use Larmias\HttpServer\Handler\SseHandler;
use LarmiasTest\Ai\Assistant\Support\DemoConfig;
use LarmiasTest\Ai\Assistant\Support\FlowStream;
use LarmiasTest\Ai\Assistant\Support\PendingStore;
use LarmiasTest\Ai\Assistant\Support\PriceList;
use LarmiasTest\Ai\Assistant\Support\SampleOrders;
use LarmiasTest\TestCase;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * 报价确认与收货确认流程的离线测试：流程全程不调用模型。
 *
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FlowCaseTest extends TestCase
{
    private string $storage;

    private Container $testContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testContainer = new Container();
        $container = $this->testContainer;
        $container->bind(ConfigInterface::class, new Config([]));
        $container->bind(EventDispatcherInterface::class, new EventDispatcher(new ListenerProvider()));
        $this->storage = LARMIAS_RUNTIME_PATH . '/assistant-flow-test-' . bin2hex(random_bytes(6));

        if (! $container->has(\Larmias\Ai\Agent\Contracts\AgentManagerInterface::class)) {
            (new AiServiceProvider($container))->register();
        }

        if (! $container->has(CacheManagerInterface::class)) {
            (new CacheServiceProvider($container))->register();
        }

        DemoConfig::register($container, $this->storage);
    }

    public function testDemoConfigRegistersFlowDefinitionsAndRouter(): void
    {
        $config = $this->testContainer->get(ConfigInterface::class);

        $this->assertSame('assistant-router', DemoConfig::ROUTER);
        $this->assertNotNull($config->get('ai.agents.' . DemoConfig::ROUTER . '.class'));
        $this->assertNotNull($config->get('ai.workflow.definitions.' . DemoConfig::QUOTE . '.class'));
        $this->assertNotNull($config->get('ai.workflow.definitions.' . DemoConfig::DELIVERY . '.class'));
    }

    public function testPriceListQuotesKnownProduct(): void
    {
        $quote = PriceList::quote('A4 打印纸', 20);

        $this->assertTrue($quote['ok']);
        $this->assertSame('A4 打印纸', $quote['product']);
        $this->assertSame('箱', $quote['unit']);
        $this->assertSame(168.0, $quote['unit_price']);
        $this->assertSame(3360.0, $quote['total']);
    }

    public function testPriceListRejectsUnknownProduct(): void
    {
        $quote = PriceList::quote('火箭发动机', 1);

        $this->assertFalse($quote['ok']);
        $this->assertStringContainsString('没有找到', (string)($quote['message'] ?? ''));
        $this->assertStringContainsString('A4 打印纸', (string)($quote['message'] ?? ''));

        $this->assertFalse(PriceList::quote('A4打印纸', 0)['ok']);
    }

    public function testQuoteWorkflowConfirmsAndCreatesQuotation(): void
    {
        $manager = $this->workflowManager();

        $state = $manager->make(DemoConfig::QUOTE, 'quote-confirm')
            ->start(['product' => 'A4 打印纸', 'spec' => '', 'quantity' => 20]);

        $this->assertTrue($state->isInterrupted());
        $this->assertSame(WorkflowStatus::Suspended, $manager->status(DemoConfig::QUOTE, 'quote-confirm')?->status);
        $this->assertStringContainsString('【报价】', (string)$state->get('pending_text'));
        $this->assertStringContainsString('¥3,360.00', (string)$state->get('pending_text'));

        $workflow = $manager->make(DemoConfig::QUOTE, 'quote-confirm');
        $request = $workflow->pending();
        $this->assertInstanceOf(ApprovalRequest::class, $request);
        $this->assertSame('请确认报价', $request->getMessage());

        $ids = array_map(static fn ($action): string => $action->id, $request->getActions());
        $this->assertSame(['quote_confirm', 'quote_cancel'], $ids);

        // 新实例恢复同一 runId，等价于 HTTP 请求里跨请求确认
        $state = $manager->make(DemoConfig::QUOTE, 'quote-confirm')->resume(['action' => 'quote_confirm']);

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('confirmed', $state->get('decision'));
        $this->assertStringContainsString('【正式报价单】', (string)$state->get('last_output'));
        $this->assertStringContainsString('¥3,360.00', (string)$state->get('last_output'));

        // 完成后运行已释放（未配置 retain_completion 时快照为 null）
        $snapshot = $manager->status(DemoConfig::QUOTE, 'quote-confirm');
        $this->assertTrue($snapshot === null || $snapshot->status === WorkflowStatus::Completed);
    }

    public function testQuoteWorkflowCancelsWithoutQuotation(): void
    {
        $manager = $this->workflowManager();

        $state = $manager->make(DemoConfig::QUOTE, 'quote-cancel')
            ->start(['product' => '硒鼓', 'spec' => '', 'quantity' => 2]);

        $this->assertTrue($state->isInterrupted());
        $this->assertStringContainsString('¥520.00', (string)$state->get('pending_text'));

        $state = $manager->make(DemoConfig::QUOTE, 'quote-cancel')->resume(['action' => 'quote_cancel']);

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('cancelled', $state->get('decision'));
        $this->assertStringContainsString('已取消报价', (string)$state->get('last_output'));
        $this->assertStringNotContainsString('正式报价单', (string)$state->get('last_output'));
    }

    public function testQuoteWorkflowTimeoutDoesNotCreateQuotation(): void
    {
        $manager = $this->workflowManager();

        $state = $manager->make(DemoConfig::QUOTE, 'quote-expired')
            ->start(['product' => '瓶装水', 'spec' => '', 'quantity' => 10, 'valid_seconds' => -10]);

        $this->assertTrue($state->isInterrupted());

        $state = $manager->make(DemoConfig::QUOTE, 'quote-expired')->resume();

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('expired', $state->get('decision'));
        $this->assertStringContainsString('已超时失效', (string)$state->get('last_output'));
    }

    public function testQuoteWorkflowFailsGracefullyForUnknownProduct(): void
    {
        $manager = $this->workflowManager();

        $state = $manager->make(DemoConfig::QUOTE, 'quote-failed')
            ->start(['product' => '火箭发动机', 'spec' => '', 'quantity' => 1]);

        $this->assertFalse($state->isInterrupted());
        $this->assertStringContainsString('没有找到', (string)$state->get('last_output'));
    }

    public function testDeliveryWorkflowConfirmsReceipt(): void
    {
        $manager = $this->workflowManager();
        $order = $this->sampleOrder();

        $state = $manager->make(DemoConfig::DELIVERY, 'delivery-receive')->start($order);

        $this->assertTrue($state->isInterrupted());
        $this->assertStringContainsString('【收货确认】SO-TEST-001', (string)$state->get('pending_text'));

        $request = $manager->make(DemoConfig::DELIVERY, 'delivery-receive')->pending();
        $this->assertInstanceOf(ApprovalRequest::class, $request);
        $ids = array_map(static fn ($action): string => $action->id, $request->getActions());
        $this->assertSame(['delivery_receive', 'delivery_problem'], $ids);

        $state = $manager->make(DemoConfig::DELIVERY, 'delivery-receive')->resume(['action' => 'delivery_receive']);

        $this->assertFalse($state->isInterrupted());
        $this->assertSame('receive', $state->get('delivery_decision'));
        $this->assertStringContainsString('已确认收货', (string)$state->get('last_output'));
    }

    public function testDeliveryWorkflowReportsProblem(): void
    {
        $manager = $this->workflowManager();

        $manager->make(DemoConfig::DELIVERY, 'delivery-problem')->start($this->sampleOrder());
        $state = $manager->make(DemoConfig::DELIVERY, 'delivery-problem')->resume(['action' => 'delivery_problem']);

        $this->assertSame('problem', $state->get('delivery_decision'));
        $this->assertStringContainsString('已登记收货异常', (string)$state->get('last_output'));
    }

    public function testPendingStorePutGetForget(): void
    {
        /** @var PendingStore $store */
        $store = $this->testContainer->get(PendingStore::class);

        $record = ['flow' => 'quote', 'workflow' => DemoConfig::QUOTE, 'run_id' => 'quote-1', 'text' => '报价', 'message' => '请确认报价', 'actions' => [], 'expires_at' => null, 'created_at' => time()];

        $store->put('thread-a', $record);
        $this->assertSame($record, $store->get('thread-a'));
        $this->assertNull($store->get('thread-b'));

        $store->forget('thread-a');
        $this->assertNull($store->get('thread-a'));
    }

    public function testSampleOrdersRotateProductsWithoutRepeat(): void
    {
        /** @var StoreFactory $stores */
        $stores = $this->testContainer->get(StoreFactory::class);
        $cache = $stores->cache(DemoConfig::CACHE_STORE);

        $first = SampleOrders::next($cache);
        $second = SampleOrders::next($cache);

        $this->assertNotSame($first['order_no'], $second['order_no']);
        $this->assertNotSame($first['product'], $second['product']);
        $this->assertMatchesRegularExpression('/^SO-\d{8}-\d{3}$/', $first['order_no']);
        $this->assertStringContainsString('SO-', $first['order_no']);
    }

    public function testFlowStreamEmitsPendingAndClearsAfterResume(): void
    {
        $manager = $this->workflowManager();
        /** @var PendingStore $pending */
        $pending = $this->testContainer->get(PendingStore::class);
        $thread = 'flow-thread';

        // 启动：发出 message + pending，并写入待确认记录
        [$buffer, $handler] = $this->sse();
        $workflow = $manager->make(DemoConfig::QUOTE, 'quote-stream');
        (new FlowStream($handler, $pending))->run($workflow, $thread, 'quote', ['product' => 'A4 打印纸', 'spec' => '', 'quantity' => 1]);

        $output = (string)$buffer['out'];
        $this->assertStringContainsString('event: pending', $output);
        $this->assertStringContainsString('quote_confirm', $output);
        $this->assertStringContainsString('event: done', $output);

        $record = $pending->get($thread);
        $this->assertNotNull($record);
        $this->assertSame('quote', $record['flow']);
        $this->assertSame(DemoConfig::QUOTE, $record['workflow']);
        $this->assertSame('quote-stream', $record['run_id']);

        // 确认：发出最终报价单，并清掉待确认记录
        [$resumeBuffer, $resumeHandler] = $this->sse();
        $resumedWorkflow = $manager->make(DemoConfig::QUOTE, 'quote-stream');
        (new FlowStream($resumeHandler, $pending))->resume($resumedWorkflow, $thread, 'quote', ['action' => 'quote_confirm']);

        $resumeOutput = (string)$resumeBuffer['out'];
        $this->assertStringContainsString('【正式报价单】', $resumeOutput);
        $this->assertStringContainsString('event: done', $resumeOutput);
        $this->assertNull($pending->get($thread));
    }

    /**
     * @return array{0: \ArrayObject<string, string>, 1: SseHandler}
     */
    private function sse(): array
    {
        $buffer = new \ArrayObject(['out' => '']);
        $response = $this->createMock(ResponseInterface::class);
        $response->method('write')->willReturnCallback(static function (string $data) use ($buffer): bool {
            $buffer['out'] .= $data;

            return true;
        });
        $response->method('end')->willReturnCallback(static function (string $data = '') use ($buffer): void {
            $buffer['out'] .= $data;
        });

        return [$buffer, new SseHandler($response)];
    }

    private function workflowManager(): WorkflowManagerInterface
    {
        /** @var WorkflowManagerInterface $manager */
        $manager = $this->testContainer->get(WorkflowManagerInterface::class);

        return $manager;
    }

    /**
     * @return array<string, mixed>
     */
    private function sampleOrder(): array
    {
        return [
            'order_no' => 'SO-TEST-001',
            'product' => 'A4 打印纸',
            'spec' => '70g 500张/包',
            'unit' => '箱',
            'quantity' => 20,
            'status' => '已送达',
            'delivered_at' => '2026-12-19 11:40',
        ];
    }
}