<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\RAG;

use NeuronAI\RAG\Document;
use NeuronAI\RAG\Embeddings\EmbeddingsProviderInterface;

use function abs;
use function array_map;
use function count;
use function crc32;
use function mb_str_split;

/**
 * 确定性假嵌入：按字符编码生成固定维度向量，离线可测且结果可复现。
 */
class FakeEmbeddings implements EmbeddingsProviderInterface
{
    /**
     * @var array<int, int> 每次批量请求的条数，用于验证批量限制
     */
    public array $batches = [];

    public function __construct(protected int $dimensions = 8)
    {
    }

    public function embedText(string $text): array
    {
        $vector = array_fill(0, $this->dimensions, 0.0);

        foreach (mb_str_split($text) as $char) {
            if ($char === ' ' || $char === "\n") {
                continue;
            }

            $vector[abs(crc32($char)) % $this->dimensions] += 1.0;
        }

        $norm = 0.0;

        foreach ($vector as $value) {
            $norm += $value * $value;
        }

        $norm = $norm > 0 ? sqrt($norm) : 1.0;

        return array_map(static fn (float $value): float => $value / $norm, $vector);
    }

    public function embedDocument(Document $document): Document
    {
        return $document->setEmbedding($this->embedText($document->getContent()));
    }

    public function embedDocuments(array $documents): array
    {
        $this->batches[] = count($documents);

        foreach ($documents as $index => $document) {
            $documents[$index] = $this->embedDocument($document);
        }

        return $documents;
    }
}
