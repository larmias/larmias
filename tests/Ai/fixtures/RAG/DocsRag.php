<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\RAG;

use Larmias\Ai\Agent\RAG\RagAgent;

/**
 * RAG 夹具：只声明提示词，向量库与嵌入由 AgentManager 注入。
 */
class DocsRag extends RagAgent
{
    protected function instructions(): string
    {
        return '只根据检索到的资料回答，资料里没有就直说没有。';
    }

    protected function tools(): array
    {
        return [];
    }
}
