<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Cache\Driver\File;
use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use LarmiasTest\Ai\Assistant\Agent\ChatAgent;
use LarmiasTest\Ai\Assistant\Agent\RouterAgent;
use LarmiasTest\Ai\Assistant\Agent\SummaryAgent;
use LarmiasTest\Ai\Assistant\Workflow\DeliveryWorkflow;
use LarmiasTest\Ai\Assistant\Workflow\PlanWorkflow;
use LarmiasTest\Ai\Assistant\Workflow\QuoteWorkflow;
use NeuronAI\Providers\OpenAILike;
use NeuronAI\Workflow\Persistence\FilePersistence;

use function defined;
use function dirname;
use function rtrim;
use function trim;
use function Larmias\Support\env;

/**
 * 案例自带配置：在应用启动后注册到全局配置，不改动 tests/App 的共享文件。
 *
 * - 统一接入真实模型（任何 OpenAI 兼容服务），必须提供 API Key 才能启动
 * - 模型配置读取 tests/App/.env 的 AI_API_KEY / AI_BASE_URI / AI_MODEL（也支持环境变量传入）
 * - 会话统一落在 tests/App/runtime/assistant 下的 file 缓存，不依赖 Redis
 */
final class DemoConfig
{
    public const AGENT = 'assistant';

    public const PROVIDER = 'assistant';

    public const MEMORY = 'assistant';

    public const CACHE_STORE = 'assistant-cache';

    public const WORKFLOW_STORE = 'assistant-flow';

    public const PLAN = 'assistant-plan';

    public const ROUTER = 'assistant-router';

    public const QUOTE = 'assistant-quote';

    public const DELIVERY = 'assistant-delivery';

    public const SUMMARY_AGENT = 'assistant-summary';

    public static function register(ContainerInterface $container, ?string $storage = null): void
    {
        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);

        $storage ??= self::storagePath();

        $config->set([
            // 案例自带文件缓存，不依赖宿主应用的 cache 配置与 Redis
            'cache.default' => self::CACHE_STORE,
            'cache.stores.' . self::CACHE_STORE => [
                'driver' => File::class,
                'packer' => PhpSerializerPacker::class,
                'path' => $storage . '/cache',
                'expire' => 0,
                'prefix' => '',
                'cache_sub_dir' => false,
                'hash_type' => 'md5',
            ],
            'ai.providers.' . self::PROVIDER => self::liveProvider(),
            'ai.memory.stores.' . self::MEMORY => [
                'driver' => CacheMessageStore::class,
                'store' => self::CACHE_STORE,
                'prefix' => 'ai:assistant:chat:',
                'ttl' => 7200,
            ],
            'ai.workflow.persistence' => 'file',
            'ai.workflow.stores.' . self::WORKFLOW_STORE => [
                'driver' => FilePersistence::class,
                'directory' => $storage . '/flow',
            ],
            'ai.workflow.definitions.' . self::PLAN => [
                'class' => PlanWorkflow::class,
                'persistence' => self::WORKFLOW_STORE,
            ],
            // 询价报价：算价（纯代码）→ 等确认（人工卡点）→ 生成正式报价单
            'ai.workflow.definitions.' . self::QUOTE => [
                'class' => QuoteWorkflow::class,
                'persistence' => self::WORKFLOW_STORE,
            ],
            // 收货确认：整理收货通知（纯代码）→ 等用户确认收货/反馈异常
            'ai.workflow.definitions.' . self::DELIVERY => [
                'class' => DeliveryWorkflow::class,
                'persistence' => self::WORKFLOW_STORE,
            ],
            'ai.agents.' . self::AGENT => [
                'class' => ChatAgent::class,
                'provider' => self::PROVIDER,
                'memory' => self::MEMORY,
                'persistence' => self::WORKFLOW_STORE,
                'context_window' => 8000,
                'history_trim_ratio' => 0.5,
                'tool_max_runs' => 4,
            ],
            // 分诊：判断是否询价并抽取产品/数量/规格，命中了才启动报价流程
            'ai.agents.' . self::ROUTER => [
                'class' => RouterAgent::class,
                'provider' => self::PROVIDER,
                'memory' => self::MEMORY,
                'persistence' => self::WORKFLOW_STORE,
                'output_class' => RouteIntent::class,
                'context_window' => 2000,
            ],
            // 工作流汇总节点：不带工具，保证固定流程只有一次模型调用
            'ai.agents.' . self::SUMMARY_AGENT => [
                'class' => SummaryAgent::class,
                'provider' => self::PROVIDER,
                'memory' => self::MEMORY,
                'persistence' => self::WORKFLOW_STORE,
                'context_window' => 8000,
            ],
        ]);

        // 会话索引与聊天记录共用同一个文件缓存，随案例目录一起落盘
        $container->bind(
            ThreadIndex::class,
            new ThreadIndex($container->get(StoreFactory::class)->cache(self::CACHE_STORE))
        );
        // 当前会话待确认的报价 / 收货流程（刷新页面后可恢复确认按钮）
        $container->bind(
            PendingStore::class,
            new PendingStore($container->get(StoreFactory::class)->cache(self::CACHE_STORE))
        );
    }

    /**
     * 案例自己的存储目录：固定落在 tests/App/runtime/assistant。
     *
     * 这里不使用 LARMIAS_RUNTIME_PATH：PHPUnit 的运行时目录是临时的，
     * 进程退出后会被清理，历史会话就无法跨进程查看。
     */
    public static function storagePath(): string
    {
        return dirname(__DIR__, 3) . '/App/runtime/assistant';
    }

    public static function model(): string
    {
        $model = self::envString('AI_MODEL');

        if ($model !== '') {
            return $model;
        }

        return self::deepseekKey() !== '' ? 'deepseek-flash' : 'gpt-4o-mini';
    }

    /**
     * 是否已配置可用的 API Key。
     */
    public static function hasApiKey(): bool
    {
        return self::apiKey() !== '';
    }

    /**
     * @return array<string, mixed>
     */
    private static function liveProvider(): array
    {
        $baseUri = self::envString('AI_BASE_URI');

        if ($baseUri === '') {
            $baseUri = self::deepseekKey() !== '' && self::apiKey() === self::deepseekKey()
                ? 'https://api.deepseek.com/v1'
                : 'https://api.openai.com/v1';
        }

        return [
            'driver' => OpenAILike::class,
            'base_uri' => rtrim($baseUri, '/'),
            'key' => self::apiKey(),
            'model' => self::model(),
        ];
    }

    public static function apiKey(): string
    {
        $key = self::envString('AI_API_KEY');

        if ($key !== '') {
            return $key;
        }

        $key = self::deepseekKey();

        return $key !== '' ? $key : self::envString('OPENAI_API_KEY');
    }

    private static function deepseekKey(): string
    {
        return self::envString('DEEPSEEK_API_KEY');
    }

    /**
     * 读取环境变量字符串，兼容 .env 与进程环境变量。
     */
    private static function envString(string $name): string
    {
        return trim((string) env($name, ''));
    }
}
