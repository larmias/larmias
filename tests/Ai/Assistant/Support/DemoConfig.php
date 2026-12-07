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
use LarmiasTest\Ai\Assistant\Agent\SummaryAgent;
use LarmiasTest\Ai\Assistant\Workflow\PlanWorkflow;
use NeuronAI\Providers\OpenAILike;
use NeuronAI\Workflow\Persistence\FilePersistence;

use function defined;
use function dirname;
use function getenv;
use function rtrim;
use function strtolower;
use function trim;

/**
 * 案例自带配置：在应用启动后注册到全局配置，不改动 tests/App 的共享文件。
 *
 * - 有 API Key 时走真实模型（任何 OpenAI 兼容服务）
 * - 没有 Key 或显式 AI_MOCK=1 时走本地 mock 服务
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

    public const SUMMARY_AGENT = 'assistant-summary';

    public const MOCK_MODEL = 'demo-model';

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
            'ai.providers.' . self::PROVIDER => self::isMock() ? self::mockProvider() : self::liveProvider(),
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
            'ai.agents.' . self::AGENT => [
                'class' => ChatAgent::class,
                'provider' => self::PROVIDER,
                'memory' => self::MEMORY,
                'persistence' => self::WORKFLOW_STORE,
                'context_window' => 8000,
                'history_trim_ratio' => 0.5,
                'tool_max_runs' => 4,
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

    /**
     * 默认无 Key 即 mock；AI_MOCK=1/0 可强制切换。
     */
    public static function isMock(): bool
    {
        $flag = strtolower(trim((string) getenv('AI_MOCK')));

        if ($flag === '1' || $flag === 'true' || $flag === 'yes') {
            return true;
        }

        if ($flag === '0' || $flag === 'false' || $flag === 'no') {
            return false;
        }

        return self::apiKey() === '';
    }

    public static function model(): string
    {
        if (self::isMock()) {
            return self::MOCK_MODEL;
        }

        $model = trim((string) getenv('AI_MODEL'));

        if ($model !== '') {
            return $model;
        }

        return self::deepseekKey() !== '' ? 'deepseek-flash' : 'gpt-4o-mini';
    }

    /**
     * @return array<string, mixed>
     */
    private static function mockProvider(): array
    {
        return [
            'driver' => MockProvider::class,
            'model' => self::MOCK_MODEL,
        ];
    }
    /**
     * @return array<string, mixed>
     */
    private static function liveProvider(): array
    {
        $baseUri = trim((string) getenv('AI_BASE_URI'));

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

    private static function apiKey(): string
    {
        $key = trim((string) getenv('AI_API_KEY'));

        if ($key !== '') {
            return $key;
        }

        $key = self::deepseekKey();

        return $key !== '' ? $key : trim((string) getenv('OPENAI_API_KEY'));
    }

    private static function deepseekKey(): string
    {
        return trim((string) getenv('DEEPSEEK_API_KEY'));
    }
}
