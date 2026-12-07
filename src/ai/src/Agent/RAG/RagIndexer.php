<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\CacheInterface;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\VectorStore\Filter\Filter;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;

use function count;
use function file_get_contents;
use function hash_file;
use function is_dir;
use function is_file;
use function ksort;
use function rtrim;
use function sha1;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;

/**
 * Markdown 索引流水线：读取目录 → 切块 → 嵌入 → 写入向量库。
 *
 * 以内容哈希判断是否需要重建；同一来源重建时先按 source_id 删除旧块，避免重复召回。
 * 传入缓存时哈希清单可跨进程复用，否则每次运行都会重新嵌入。
 */
class RagIndexer
{
    public function __construct(
        protected VectorStoreInterface $store,
        protected EmbeddingsProviderInterface $embeddings,
        protected MarkdownSplitter $splitter = new MarkdownSplitter(),
        protected ?CacheInterface $cache = null,
        protected string $manifestPrefix = 'ai:rag:manifest:',
    ) {
    }

    /**
     * @return array{files: int, indexed: int, skipped: int, chunks: int}
     */
    public function indexDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            throw new AiException(sprintf('RAG source directory [%s] does not exist.', $directory));
        }

        $files = $this->markdownFiles($directory);
        $manifest = $this->loadManifest($directory);

        $stats = ['files' => count($files), 'indexed' => 0, 'skipped' => 0, 'chunks' => 0];

        foreach ($files as $file) {
            $sourceId = $this->relativePath($directory, $file);
            $hash = (string) hash_file('sha256', $file);

            if (($manifest[$sourceId] ?? null) === $hash) {
                ++$stats['skipped'];
                continue;
            }

            $chunks = $this->splitter->split((string) file_get_contents($file));

            if ($chunks === []) {
                $manifest[$sourceId] = $hash;
                continue;
            }

            $this->store->delete(Filter::eq('source_id', $sourceId));

            $documents = [];

            foreach ($chunks as $index => $chunk) {
                $document = new Document($chunk['content']);
                $document->setSourceType('markdown');
                $document->setSourceName($sourceId);
                $document->setMetadata([
                    'source_type' => 'markdown',
                    'source_id' => $sourceId,
                    'source_hash' => $hash,
                    'chunk_index' => $index,
                    'title' => $chunk['title'],
                ]);
                $documents[] = $document;
            }

            $this->embeddings->embedDocuments($documents);
            $this->store->addDocuments($documents);

            $manifest[$sourceId] = $hash;
            ++$stats['indexed'];
            $stats['chunks'] += count($documents);
        }

        $this->saveManifest($directory, $manifest);

        return $stats;
    }

    /**
     * 二次索引或检索工具需要复用同一个库.
     */
    public function store(): VectorStoreInterface
    {
        return $this->store;
    }

    /**
     * 递归收集 Markdown 文件.
     * @return array<int, string>
     */
    protected function markdownFiles(string $directory): array
    {
        $files = [];
        $this->collect($directory, $files);
        sort($files);

        return $files;
    }

    /**
     * @param array<int, string> $files
     */
    protected function collect(string $directory, array &$files): void
    {
        $entries = scandir($directory) ?: [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                continue;
            }

            $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($path)) {
                $this->collect($path, $files);
                continue;
            }

            if (is_file($path) && preg_match('/\.(md|markdown)$/i', $entry) === 1) {
                $files[] = $path;
            }
        }
    }

    protected function relativePath(string $directory, string $file): string
    {
        $base = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file);
    }

    /**
     * @return array<string, string>
     */
    protected function loadManifest(string $directory): array
    {
        if ($this->cache === null) {
            return [];
        }

        $manifest = $this->cache->get($this->manifestKey($directory), []);

        return is_array($manifest) ? $manifest : [];
    }

    /**
     * @param array<string, string> $manifest
     */
    protected function saveManifest(string $directory, array $manifest): void
    {
        if ($this->cache === null) {
            return;
        }

        ksort($manifest);
        $this->cache->set($this->manifestKey($directory), $manifest, 0);
    }

    protected function manifestKey(string $directory): string
    {
        return $this->manifestPrefix . sha1(rtrim($directory, DIRECTORY_SEPARATOR));
    }
}
