<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use NeuronAI\RAG\Schema\DocumentField;
use NeuronAI\RAG\Schema\DocumentSchema;

/**
 * 索引写入的元数据契约，向量库据此校验过滤字段。
 */
final class RagDocumentSchema
{
    public static function make(): DocumentSchema
    {
        return DocumentSchema::of(
            DocumentField::string('source_type')->required(),
            DocumentField::string('source_id')->required()->filterable(),
            DocumentField::string('source_hash')->required(),
            DocumentField::integer('chunk_index')->required(),
            DocumentField::string('title'),
        );
    }
}
