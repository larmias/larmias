<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\CacheInterface;
use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;
use NeuronAI\RAG\VectorStore\Filter\Filter;
use NeuronAI\RAG\VectorStore\VectorStoreInterface;

use function array_diff_key;
use function array_keys;
use function basename;
use function count;
use function file_get_contents;
use function hash_file;
use function is_dir;
use function is_file;
use function is_link;
use function ksort;
use function preg_match;
use function rtrim;
use function scandir;
use function sha1;
use function sort;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;

use const DIRECTORY_SEPARATOR;

/**
 * Markdown 索引流水线：读取目录 → 切块 → 嵌入 → 写入向量库。
 *
 * 以内容哈希判断是否需要重建；同一来源重建时先按 source_id 删除旧块，避免重复召回。
 * 传入缓存时哈希清单可跨进程复用，并据此清理已删除来源的旧块；不传缓存时清单为空，每次运行都会重新嵌入。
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
     * @return array{files: int, indexed: int, skipped: int, chunks: int, removed: int}
     */
    public function indexDirectory(string $directory): array
    {
        if (! is_dir($directory)) {
            throw new AiException(sprintf('RAG source directory [%s] does not exist.', $directory));
        }

        $files = $this->markdownFiles($directory);
        $manifest = $this->loadManifest($directory);

        $stats = ['files' => count($files), 'indexed' => 0, 'skipped' => 0, 'chunks' => 0, 'removed' => 0];
        $present = [];

        foreach ($files as $file) {
            $sourceId = $this->relativePath($directory, $file);
            $present[$sourceId] = true;
            $hash = hash_file('sha256', $file);

            if ($hash === false) {
                // 暂时读不到文件时保留旧分块与旧清单，下一次索引重试
                ++$stats['skipped'];
                continue;
            }

            if (($manifest[$sourceId] ?? null) === $hash) {
                ++$stats['skipped'];
                continue;
            }

            $content = $this->readSource($file);

            if ($content === null) {
                // 读取失败同样不能清掉旧分块，等文件恢复可读后再重建
                ++$stats['skipped'];
                continue;
            }

            $chunks = $this->splitter->split($content);

            if ($chunks === []) {
                // 空文件要清掉上一版留下的分片
                $this->store->delete(Filter::eq('source_id', $sourceId));
                $manifest[$sourceId] = $hash;
                continue;
            }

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
            // 内容读取与嵌入都成功后再替换旧分片，避免中途失败把上一版记录清空
            $this->store->delete(Filter::eq('source_id', $sourceId));
            $this->store->addDocuments($documents);

            $manifest[$sourceId] = $hash;
            ++$stats['indexed'];
            $stats['chunks'] += count($documents);
        }

        // 清单里有、磁盘上已不存在的来源：旧分片必须一并删除，否则会被继续召回
        foreach (array_keys(array_diff_key($manifest, $present)) as $sourceId) {
            $this->store->delete(Filter::eq('source_id', (string) $sourceId));
            unset($manifest[$sourceId]);
            ++$stats['removed'];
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
     * 读取来源文件；读取失败返回 null，调用方保留旧分块并下次重试.
     */
    protected function readSource(string $file): ?string
    {
        $content = file_get_contents($file);

        return $content === false ? null : $content;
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

            // 符号链接可能指向目录外甚至自身，跳过避免越界或死循环
            if (is_link($path)) {
                continue;
            }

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
