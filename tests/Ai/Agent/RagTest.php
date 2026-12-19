<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\AgentManager;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\BatchedEmbeddings;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\MarkdownSplitter;
use Larmias\Ai\Agent\RAG\RagDocumentSchema;
use Larmias\Ai\Agent\RAG\RagIndexer;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\AiManager;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\ProviderFactory;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory as MemoryCache;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use LarmiasTest\Ai\Fixtures\RAG\DocsRag;
use LarmiasTest\Ai\Fixtures\RAG\FakeEmbeddings;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\Retrieval\SimilarityRetrieval;
use NeuronAI\RAG\VectorStore\MemoryVectorStore;
use NeuronAI\RAG\VectorStore\SearchRequest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * 最小 RAG 闭环：嵌入批量限制、Markdown 切块、索引增量、检索。
 *
 * @internal
 * @coversNothing
 */
class RagTest extends TestCase
{
    protected string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/larmias-rag-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->dir);
    }

    public function testBatchedEmbeddingsRespectsLimit(): void
    {
        $inner = new FakeEmbeddings();
        $batched = new BatchedEmbeddings($inner, 10);

        $documents = [];

        for ($i = 0; $i < 25; ++$i) {
            $documents[] = new Document('文档 ' . $i);
        }

        $result = $batched->embedDocuments($documents);

        $this->assertCount(25, $result);
        $this->assertSame([10, 10, 5], $inner->batches);
        $this->assertCount(8, $result[0]->getEmbedding());
    }

    public function testSplitterKeepsSectionTitle(): void
    {
        $splitter = new MarkdownSplitter(120, 20);
        $chunks = $splitter->split("# 总览\n\n介绍。\n\n## 安装\n\n" . str_repeat('安装步骤很长。', 40));

        $this->assertGreaterThan(1, count($chunks));
        $this->assertStringContainsString('安装', $chunks[1]['content']);
        $this->assertSame('安装', $chunks[1]['title']);
    }

    public function testSplitterSkipsHeadingsInsideCodeFences(): void
    {
        $splitter = new MarkdownSplitter(400, 20);
        $chunks = $splitter->split("# 示例\n\n```bash\n# 这是注释\ncomposer install\n```\n\n## 下一节\n\n正文");
        $titles = array_column($chunks, 'title');

        $this->assertSame(['示例', '下一节'], $titles);
        $this->assertStringContainsString('# 这是注释', $chunks[0]['content']);
        $this->assertStringContainsString('正文', $chunks[1]['content']);
        $this->assertStringNotContainsString('# 这是注释', $chunks[1]['content']);
    }

    public function testSplitterDoesNotTreatIndentedLeadingCodeAsHeading(): void
    {
        $splitter = new MarkdownSplitter(400, 20);
        $chunks = $splitter->split("    # 注释\n    echo 1\n\n# 真正标题\n\n正文");

        $this->assertSame(['', '真正标题'], array_column($chunks, 'title'));
        $this->assertStringStartsWith('    # 注释', $chunks[0]['content']);
    }

    public function testIndexerIndexesAndSkipsUnchanged(): void
    {
        $this->write('guide/install.md', "# 安装\n\n执行 composer install。");
        $this->write('guide/usage.md', "# 使用\n\n调用 Ai::agent() 即可。");

        $indexer = $this->indexer();

        $first = $indexer->indexDirectory($this->dir);

        $this->assertSame(2, $first['files']);
        $this->assertSame(2, $first['indexed']);
        $this->assertSame(0, $first['skipped']);
        $this->assertGreaterThanOrEqual(2, $first['chunks']);

        $second = $indexer->indexDirectory($this->dir);

        $this->assertSame(0, $second['indexed']);
        $this->assertSame(2, $second['skipped']);
    }

    public function testIndexerReplacesChangedFileWithoutDuplicates(): void
    {
        $this->write('guide.md', "# 标题\n\n第一版内容。");

        $indexer = $this->indexer();
        $indexer->indexDirectory($this->dir);

        $before = $this->countChunks($indexer);

        $this->write('guide.md', "# 标题\n\n第二版内容，比之前稍微长一点。");
        $stats = $indexer->indexDirectory($this->dir);

        $this->assertSame(1, $stats['indexed']);
        $this->assertSame($before, $this->countChunks($indexer));
    }

    public function testIndexerRemovesDeletedSources(): void
    {
        $this->write('a.md', "# 协程\n\n协程是用户态的轻量线程。");
        $this->write('b.md', "# 缓存\n\n缓存使用文件或 Redis 存储会话。");

        $indexer = $this->indexer();
        $indexer->indexDirectory($this->dir);
        $this->assertSame(2, $this->countChunks($indexer));

        unlink($this->dir . '/a.md');
        $stats = $indexer->indexDirectory($this->dir);

        $this->assertSame(1, $stats['removed']);
        $this->assertSame(1, $this->countChunks($indexer));
    }

    public function testIndexerClearsChunksWhenSourceBecomesEmpty(): void
    {
        $this->write('a.md', "# 协程\n\n协程是用户态的轻量线程。");

        $indexer = $this->indexer();
        $indexer->indexDirectory($this->dir);
        $this->assertSame(1, $this->countChunks($indexer));

        $this->write('a.md', '');
        $stats = $indexer->indexDirectory($this->dir);

        $this->assertSame(0, $stats['removed']);
        $this->assertSame(0, $this->countChunks($indexer));
    }

    public function testIndexerKeepsOldChunksWhenSourceCannotBeRead(): void
    {
        $container = new Container();
        $indexer = new class(new MemoryVectorStore(50, RagDocumentSchema::make()), new FakeEmbeddings(), new MarkdownSplitter(200, 40), new Cache(new MemoryCache($container, ['prefix' => 'rag-read-fail:']), 'memory', new EventDispatcher(new ListenerProvider()))) extends RagIndexer {
            public bool $fail = false;

            protected function readSource(string $file): ?string
            {
                return $this->fail ? null : parent::readSource($file);
            }
        };

        $this->write('a.md', "# 标题\n\n第一版内容。");
        $indexer->indexDirectory($this->dir);
        $this->assertSame(1, $this->countChunks($indexer));

        $this->write('a.md', "# 标题\n\n第二版内容。");
        $indexer->fail = true;
        $failed = $indexer->indexDirectory($this->dir);

        $this->assertSame(0, $failed['indexed']);
        $this->assertSame(1, $failed['skipped']);
        $this->assertSame(1, $this->countChunks($indexer));

        $indexer->fail = false;
        $retried = $indexer->indexDirectory($this->dir);

        $this->assertSame(1, $retried['indexed']);
        $this->assertSame(1, $this->countChunks($indexer));
    }

    public function testRetrievalFindsMatchingSection(): void
    {
        $this->write('a.md', "# 协程\n\n协程是用户态的轻量线程，切换成本很低。");
        $this->write('b.md', "# 缓存\n\n缓存使用文件或 Redis 存储会话。");

        $indexer = $this->indexer();
        $indexer->indexDirectory($this->dir);

        $retrieval = new SimilarityRetrieval(
            $indexer->store(),
            new FakeEmbeddings()
        );

        $documents = $retrieval->retrieve(new UserMessage('协程 轻量线程'));

        $this->assertNotEmpty($documents);
        $this->assertStringContainsString('协程', $documents[0]->getContent());
    }

    public function testAgentManagerInjectsRagDependencies(): void
    {
        $manager = $this->manager();

        /** @var DocsRag $agent */
        $agent = $manager->make('docs', 'thread-1');

        $this->assertInstanceOf(DocsRag::class, $agent);
        $this->assertInstanceOf(MemoryVectorStore::class, $agent->resolveVectorStore());
        $this->assertInstanceOf(FakeEmbeddings::class, $agent->resolveEmbeddingsProvider());
    }

    protected function countChunks(RagIndexer $indexer): int
    {
        $documents = $indexer->store()->search(new SearchRequest(
            embedding: (new FakeEmbeddings())->embedText('内容'),
            topK: 50
        ));

        return count(is_array($documents) ? $documents : iterator_to_array($documents, false));
    }

    protected function indexer(): RagIndexer
    {
        $container = new Container();

        return new RagIndexer(
            new MemoryVectorStore(50, RagDocumentSchema::make()),
            new FakeEmbeddings(),
            new MarkdownSplitter(200, 40),
            new Cache(
                new MemoryCache($container, ['prefix' => 'rag:']),
                'memory',
                new EventDispatcher(new ListenerProvider())
            )
        );
    }

    protected function write(string $relative, string $content): void
    {
        $path = $this->dir . '/' . $relative;
        $dir = dirname($path);

        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }

        file_put_contents($path, $content);
    }

    protected function remove(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $target = $path . '/' . $entry;
            is_dir($target) ? $this->remove($target) : unlink($target);
        }

        rmdir($path);
    }

    protected function manager(): AgentManager
    {
        $config = new Config(['ai' => [
            'default' => 'deepseek',
            'providers' => [
                'deepseek' => ['driver' => 'deepseek', 'key' => 'sk-test', 'model' => 'deepseek-chat'],
            ],
            'agents' => [
                'docs' => [
                    'class' => DocsRag::class,
                    'provider' => 'deepseek',
                    'memory' => 'memory',
                    'store' => 'memory',
                    'embeddings' => 'fake',
                ],
            ],
            'rag' => [
                'embeddings' => [
                    'default' => 'fake',
                    'providers' => [
                        'fake' => ['driver' => FakeEmbeddings::class],
                    ],
                ],
                'stores' => [
                    'default' => 'memory',
                    'memory' => ['driver' => 'memory', 'top_k' => 4],
                ],
            ],
            'skills' => [],
            'memory' => [
                'default' => 'memory',
                'stores' => ['memory' => ['driver' => 'memory']],
            ],
            'workflow' => [
                'persistence' => 'memory',
                'stores' => ['memory' => ['driver' => 'memory']],
            ],
            'http' => ['client' => 'curl'],
        ]]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);

        $factory = new ProviderFactory($config, new HttpClientFactory($container, $config));
        $ai = new AiManager($config, $factory);
        $container->bind(AiManagerInterface::class, $ai);

        return new AgentManager(
            $container,
            $config,
            $ai,
            new ToolResolver($container),
            new StoreFactory($container, $config),
            new PersistenceFactory($container, $config),
            new SkillManager($container, $config),
            new EmbeddingsFactory($container, $config),
            new VectorStoreFactory($container, $config),
            new McpManager($container, $config, new HttpClientFactory($container, $config))
        );
    }
}
