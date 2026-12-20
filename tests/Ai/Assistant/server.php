<?php

declare(strict_types=1);

use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Facade\Ai;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Constants\WorkerType;
use Larmias\Engine\Kernel;
use Larmias\Engine\Support\EventBuilder;
use Larmias\Engine\WorkerConfig;
use Larmias\Engine\WorkerMan\Driver;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Handler\SseHandler;
use Larmias\HttpServer\Routing\Router;
use Larmias\HttpServer\Server;
use LarmiasTest\Ai\Assistant\Support\ChatHistory;
use LarmiasTest\Ai\Assistant\Support\ChatStream;
use LarmiasTest\Ai\Assistant\Support\DemoConfig;
use LarmiasTest\Ai\Assistant\Support\FlowStream;
use LarmiasTest\Ai\Assistant\Support\PendingStore;
use LarmiasTest\Ai\Assistant\Support\RouteIntent;
use LarmiasTest\Ai\Assistant\Support\SampleOrders;
use LarmiasTest\Ai\Assistant\Support\ThreadIndex;
use LarmiasTest\Ai\Assistant\Support\WorkflowStream;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\WorkflowStatus;

use function Larmias\Support\env;


/**
 * 智能聊天助手案例入口。
 *
 * 启动：php tests/Ai/Assistant/server.php
 * 打开：http://127.0.0.1:9602
 *
 * 必须配置 API Key，可在 tests/App/.env 中设置，也可通过环境变量传入：
 *   AI_API_KEY（回退：DEEPSEEK_API_KEY / OPENAI_API_KEY）
 *
 * 可在 tests/App/.env 中配置的可选项：
 *   AI_CHAT_HOST / AI_CHAT_PORT   监听地址与端口
 *   AI_BASE_URI / AI_MODEL        自定义 OpenAI 兼容服务的地址与模型
 */
/** @var ApplicationInterface $app */
$app = require __DIR__ . '/../../app.php';

if (! DemoConfig::hasApiKey()) {
    fwrite(STDERR, "未配置 API Key，无法启动。请在 tests/App/.env 中设置 AI_API_KEY（或 DEEPSEEK_API_KEY / OPENAI_API_KEY），或直接通过环境变量传入。\n");
    exit(1);
}

$container = $app->getContainer();

$host = (string) env('AI_CHAT_HOST', '127.0.0.1');
$port = (int) env('AI_CHAT_PORT', 9602);

$runtime = defined('LARMIAS_RUNTIME_PATH') ? LARMIAS_RUNTIME_PATH : dirname(__DIR__, 2) . '/App/runtime';

// 有 swoole 扩展时走 Swoole 驱动，否则回退到 Workerman，两种环境都能启动
$driver = extension_loaded('swoole') ? \Larmias\Engine\Swoole\Driver::class : Driver::class;

Kernel::make($container)
    ->setDriver($driver, [])
    ->addWorker(
        WorkerConfig::build()
            ->setName('ai-assistant')
            ->setType(WorkerType::HTTP_SERVER)
            ->setHost($host)
            ->setPort($port)
            ->setSettings([
                'count' => 1,
                'worker_num' => 1,
                'pid_file' => $runtime . '/ai-assistant.pid',
                'log_file' => $runtime . '/ai-assistant.log',
            ])
            ->setCallbacks(
                EventBuilder::fromClass(Server::class)
                    ->on(Event::ON_WORKER_START, function ($worker) use ($container, $host, $port): void {
                        // 此刻应用已完成初始化，配置与服务提供者都可用
                        DemoConfig::register($container);

                        // 路由挂在当前 worker 名下，HTTP 分发器按 worker 名取路由表
                        Router::addServer($worker->getName(), static function () use ($container): void {
                            registerAssistantRoutes($container);
                        });

                        echo sprintf(
                            "AI 助手已启动：http://%s:%d  （模型：%s）\n",
                            $host,
                            $port,
                            DemoConfig::model()
                        );
                    })
                    ->build()
            )
    )
    ->run();

function registerAssistantRoutes(ContainerInterface $container): void
{
    Router::get('/', function (ResponseInterface $response) {
        $page = __DIR__ . '/index.html';

        if (!is_file($page)) {
            return $response->raw('index.html 不存在', 'utf-8');
        }

        return $response->html((string)file_get_contents($page));
    });

    Router::get('/ai/status', function (ResponseInterface $response) {
        return $response->json([
            'mode' => 'live',
            'model' => DemoConfig::model(),
        ]);
    });

    Router::get('/ai/threads', function (ResponseInterface $response) use ($container) {
        try {
            $store = assistant_store($container);
            /** @var ThreadIndex $index */
            $index = $container->get(ThreadIndex::class);

            $threads = [];

            foreach ($index->all() as $thread => $meta) {
                $messages = ChatHistory::messages($store, $thread);

                if ($messages === []) {
                    // 消息已过期或被清空，顺手从索引里移除
                    $index->forget($thread);
                    continue;
                }

                $last = $messages[count($messages) - 1]['content'];
                $threads[] = [
                    'thread' => $thread,
                    'title' => $meta['title'] !== '' ? $meta['title'] : '未命名会话',
                    'preview' => mb_substr($last, 0, 60),
                    'updated_at' => $meta['updated_at'],
                    'message_count' => count($messages),
                ];
            }

            return $response->json(['threads' => $threads]);
        } catch (Throwable $e) {
            return $response->json(['error' => '读取会话列表失败：' . $e->getMessage(), 'threads' => []]);
        }
    });

    Router::get('/ai/history', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $thread = trim((string)$request->query('thread', ''));

        if (!assistant_thread_is_valid($thread)) {
            return $response->json(['error' => '会话标识无效']);
        }

        try {
            $messages = ChatHistory::messages(assistant_store($container), $thread);

            return $response->json(['thread' => $thread, 'messages' => $messages]);
        } catch (Throwable $e) {
            return $response->json(['error' => '读取历史记录失败：' . $e->getMessage()]);
        }
    });

    Router::post('/ai/chat', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $message = trim((string)$request->post('message', ''));
        $thread = trim((string)$request->post('thread', ''));

        if (!assistant_thread_is_valid($thread)) {
            $thread = 'web-' . bin2hex(random_bytes(6));
        }

        if ($message === '') {
            return $response->json(['error' => '消息不能为空']);
        }

        if (mb_strlen($message) > 4000) {
            return $response->json(['error' => '消息过长，请控制在 4000 字以内']);
        }

        // 先登记会话，即使模型调用失败也能在历史列表中看到这次对话
        /** @var ThreadIndex $index */
        $index = $container->get(ThreadIndex::class);
        $index->touch($thread, $message);

        /** @var PendingStore $pending */
        $pending = $container->get(PendingStore::class);
        $record = assistant_pending_record($pending, $thread);

        // 当前会话还有待确认的报价 / 收货内容：先提示用户点按钮处理
        if ($record !== null) {
            $hint = ($record['flow'] ?? '') === 'delivery'
                ? '当前有一条待确认的收货信息，请先点击上方按钮确认或反馈异常。'
                : '当前有一条待确认的报价，请先点击上方按钮确认或取消。';

            $recorder = assistant_recorder($container, $thread);
            assistant_record_user($container, $thread, $message);

            return $response->sse(function (SseHandler $handler) use ($thread, $hint, $recorder): void {
                assistant_reply_text($handler, $thread, $hint, $recorder);
            });
        }

        // 分诊：命中询价才启动报价流程，其余继续走原来的 ChatAgent
        $intent = assistant_route($thread, $message);

        if ($intent !== null && $intent->intent === 'quote') {
            $product = trim($intent->product);
            $quantity = (int)$intent->quantity;

            if ($product === '' || $quantity <= 0) {
                $hint = '好的，请告诉我要报价的产品和数量，例如：“帮我报 20 箱 A4 打印纸的价格”。';
                $recorder = assistant_recorder($container, $thread);
                assistant_record_user($container, $thread, $message);

                return $response->sse(function (SseHandler $handler) use ($thread, $hint, $recorder): void {
                    assistant_reply_text($handler, $thread, $hint, $recorder);
                });
            }

            $runId = 'quote-' . $thread . '-' . bin2hex(random_bytes(3));

            try {
                $workflow = Ai::workflow(DemoConfig::QUOTE, $runId);
            } catch (Throwable $e) {
                return $response->json(['error' => '报价流程初始化失败：' . $e->getMessage()]);
            }

            $recorder = assistant_recorder($container, $thread);
            assistant_record_user($container, $thread, $message);
            $input = ['product' => $product, 'spec' => trim($intent->spec), 'quantity' => $quantity];

            return $response->sse(function (SseHandler $handler) use ($workflow, $thread, $input, $pending, $recorder): void {
                (new FlowStream($handler, $pending, $recorder))->run($workflow, $thread, 'quote', $input);
            });
        }

        try {
            $agent = Ai::agent(DemoConfig::AGENT, $thread);
        } catch (Throwable $e) {
            return $response->json(['error' => '助手初始化失败：' . $e->getMessage()]);
        }

        return $response->sse(function (SseHandler $handler) use ($agent, $message): void {
            ChatStream::run($agent, $message, $handler);
        });
    });

    Router::post('/ai/decide', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $thread = trim((string)$request->post('thread', ''));
        $runId = trim((string)$request->post('run_id', ''));
        $action = trim((string)$request->post('action', ''));

        if (!assistant_thread_is_valid($thread) || $runId === '' || $action === '') {
            return $response->json(['error' => '参数不完整']);
        }

        /** @var PendingStore $pending */
        $pending = $container->get(PendingStore::class);
        $record = assistant_pending_record($pending, $thread);

        // 只有发起人本人的会话才有对应的挂起记录
        if ($record === null || (string)($record['run_id'] ?? '') !== $runId) {
            return $response->json(['error' => '该确认已失效或不属于当前会话']);
        }

        $ids = array_column($record['actions'] ?? [], 'id');

        if (!in_array($action, $ids, true)) {
            return $response->json(['error' => '无效的确认操作']);
        }

        $flow = (string)$record['flow'];

        try {
            $workflow = Ai::workflow((string)$record['workflow'], $runId);
        } catch (Throwable $e) {
            return $response->json(['error' => '流程初始化失败：' . $e->getMessage()]);
        }

        /** @var ThreadIndex $index */
        $index = $container->get(ThreadIndex::class);
        $index->touch($thread);

        $recorder = assistant_recorder($container, $thread);

        return $response->sse(function (SseHandler $handler) use ($workflow, $thread, $flow, $action, $pending, $recorder): void {
            (new FlowStream($handler, $pending, $recorder))->resume($workflow, $thread, $flow, ['action' => $action]);
        });
    });

    Router::get('/ai/pending', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $thread = trim((string)$request->query('thread', ''));

        if (!assistant_thread_is_valid($thread)) {
            return $response->json(['error' => '会话标识无效']);
        }

        /** @var PendingStore $pending */
        $pending = $container->get(PendingStore::class);
        $record = assistant_pending_record($pending, $thread);

        if ($record === null) {
            return $response->json(['pending' => null]);
        }

        return $response->json(['pending' => [
            'flow' => $record['flow'],
            'run_id' => $record['run_id'],
            'text' => $record['text'] ?? '',
            'message' => $record['message'] ?? '',
            'actions' => $record['actions'] ?? [],
            'expires_at' => $record['expires_at'] ?? null,
        ]]);
    });

    /**
     * 手动模拟推送收货确认：用示例订单启动收货确认流程。
     */
    Router::post('/ai/delivery/push', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $thread = trim((string)$request->post('thread', ''));

        if (!assistant_thread_is_valid($thread)) {
            return $response->json(['error' => '会话标识无效']);
        }

        /** @var PendingStore $pending */
        $pending = $container->get(PendingStore::class);

        if (assistant_pending_record($pending, $thread) !== null) {
            return $response->json(['error' => '当前会话还有待确认的内容，请先处理后再模拟推送收货']);
        }

        /** @var StoreFactory $stores */
        $stores = $container->get(StoreFactory::class);
        $order = SampleOrders::next($stores->cache(DemoConfig::CACHE_STORE));

        $runId = 'delivery-' . $thread . '-' . bin2hex(random_bytes(3));

        try {
            $workflow = Ai::workflow(DemoConfig::DELIVERY, $runId);
        } catch (Throwable $e) {
            return $response->json(['error' => '收货确认流程初始化失败：' . $e->getMessage()]);
        }

        /** @var ThreadIndex $index */
        $index = $container->get(ThreadIndex::class);
        $index->touch($thread, '模拟推送收货确认');

        $recorder = assistant_recorder($container, $thread);

        return $response->sse(function (SseHandler $handler) use ($workflow, $thread, $order, $pending, $recorder): void {
            (new FlowStream($handler, $pending, $recorder))->run($workflow, $thread, 'delivery', $order);
        });
    });

    Router::post('/ai/reset', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $thread = trim((string)$request->post('thread', ''));

        if (assistant_thread_is_valid($thread)) {
            try {
                assistant_store($container)->clear($thread);
                /** @var PendingStore $pending */
                $pending = $container->get(PendingStore::class);
                $record = $pending->get($thread);
                if ($record !== null) {
                    try {
                        Ai::abandonWorkflow((string)$record['workflow'], (string)$record['run_id']);
                    } catch (Throwable) {
                        // 运行已结束或已释放时无需处理
                    }
                    $pending->forget($thread);
                }
                /** @var ThreadIndex $index */
                $index = $container->get(ThreadIndex::class);
                $index->forget($thread);
            } catch (Throwable) {
                // 会话不存在时无需提示，前端继续用新 thread
            }
        }

        return $response->json(['ok' => true]);
    });

    /**
     * 对照演示：固定三节点的 Workflow（取时间 → 计算 → 汇总）
     *
     * 与 /ai/chat 的差别：路径写在代码里，前两步不调用模型。
     */
    Router::post('/ai/plan', function (RequestInterface $request, ResponseInterface $response) use ($container) {
        $expression = trim((string)$request->post('expression', ''));
        $thread = trim((string)$request->post('thread', ''));

        if ($expression === '') {
            return $response->json(['error' => '请输入要计算的表达式']);
        }

        if (mb_strlen($expression) > 200) {
            return $response->json(['error' => '表达式过长，请控制在 200 字以内']);
        }

        $runId = 'plan-' . (assistant_thread_is_valid($thread) ? $thread : bin2hex(random_bytes(6)));

        try {
            $workflow = Ai::workflow(DemoConfig::PLAN, $runId);
        } catch (Throwable $e) {
            return $response->json(['error' => '工作流初始化失败：' . $e->getMessage()]);
        }

        return $response->sse(function (SseHandler $handler) use ($workflow, $expression): void {
            WorkflowStream::run($workflow, ['expression' => $expression], $handler);
        });
    });
}

function assistant_thread_is_valid(string $thread): bool
{
    return preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $thread) === 1;
}

/**
 * 与 AgentManager 装配 ChatAgent 时一致的会话存储（带 agent 隔离前缀）。
 */
function assistant_store(ContainerInterface $container): MessageStoreInterface
{
    /** @var StoreFactory $stores */
    $stores = $container->get(StoreFactory::class);

    return $stores->make(DemoConfig::MEMORY, DemoConfig::AGENT);
}

/**
 * 读取当前会话的待确认记录；运行已结束/已释放时顺手清理挂起记录。
 *
 * @return null|array<string, mixed>
 */
function assistant_pending_record(PendingStore $pending, string $thread): ?array
{
    $record = $pending->get($thread);

    if ($record === null) {
        return null;
    }

    $runId = (string)($record['run_id'] ?? '');
    $workflow = (string)($record['workflow'] ?? '');

    try {
        $snapshot = ($runId !== '' && $workflow !== '') ? Ai::workflowStatus($workflow, $runId) : null;
    } catch (Throwable) {
        $snapshot = null;
    }

    if ($snapshot === null || $snapshot->status !== WorkflowStatus::Suspended || $snapshot->interrupt === null) {
        $pending->forget($thread);

        return null;
    }

    return $record;
}

/**
 * 询价分诊：结构化输出失败时返回 null，由调用方降级为聊天。
 */
function assistant_route(string $thread, string $message): ?RouteIntent
{
    try {
        $intent = Ai::structured(DemoConfig::ROUTER, $message, RouteIntent::class, 1, $thread);

        return $intent instanceof RouteIntent ? $intent : null;
    } catch (Throwable) {
        return null;
    }
}

/**
 * 把机器人展示的文本写入会话历史。
 */
function assistant_recorder(ContainerInterface $container, string $thread): Closure
{
    return static function (string $text) use ($container, $thread): void {
        try {
            assistant_store($container)->append($thread, new AssistantMessage($text));
        } catch (Throwable) {
            // 写历史失败不影响当前回复
        }
    };
}

function assistant_record_user(ContainerInterface $container, string $thread, string $text): void
{
    try {
        assistant_store($container)->append($thread, new UserMessage($text));
    } catch (Throwable) {
        // 写历史失败不影响当前回复
    }
}

/**
 * 直接回一条文本（分诊提示等非模型类回复）。
 */
function assistant_reply_text(SseHandler $handler, string $thread, string $text, ?Closure $recorder = null): void
{
    if ($recorder !== null) {
        $recorder($text);
    }

    $handler->send([
        'event' => 'meta',
        'data' => (string) json_encode(['thread' => $thread], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $handler->send([
        'event' => 'delta',
        'data' => (string) json_encode(['text' => $text], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]);
    $handler->send([
        'event' => 'done',
        'data' => '{}',
    ]);
    $handler->end();
}
