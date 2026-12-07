<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG\Embeddings;

use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;

use function array_chunk;
use function count;
use function max;

/**
 * 限制单次请求条数的嵌入装饰器。
 *
 * 兼容模式的部分服务（如阿里百炼）单请求最多 10 段文本，而 neuron 的 OpenAI 实现固定按 100 条发，
 * 因此索引前需要这层包装把批量压到服务允许的范围。
 */
class BatchedEmbeddings implements EmbeddingsProviderInterface
{
    protected int $batch;

    /**
     * @param int $batch 单次请求最多发送多少段文本
     */
    public function __construct(protected EmbeddingsProviderInterface $inner, int $batch = 10)
    {
        $this->batch = max(1, $batch);
    }

    public function embedText(string $text): array
    {
        return $this->inner->embedText($text);
    }

    public function embedDocument(Document $document): Document
    {
        return $this->inner->embedDocument($document);
    }

    public function embedDocuments(array $documents): array
    {
        if (count($documents) <= $this->batch) {
            return $this->inner->embedDocuments($documents);
        }

        $result = [];

        foreach (array_chunk($documents, $this->batch) as $chunk) {
            foreach ($this->inner->embedDocuments($chunk) as $document) {
                $result[] = $document;
            }
        }

        return $result;
    }
}
