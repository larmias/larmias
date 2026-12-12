<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use NeuronAI\StructuredOutput\SchemaProperty;

/**
 * 结构化输出测试用 DTO.
 */
final class StructuredAnswer
{
    #[SchemaProperty(title: '标题', description: '回答标题', required: true)]
    public string $title = '';

    #[SchemaProperty(title: '分数', description: '回答评分', required: true)]
    public int $score = 0;
}
