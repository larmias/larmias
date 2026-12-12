<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

/**
 * 工具声明结构化输出时实现该接口，tools/list 会带上 outputSchema。
 */
interface OutputSchemaAwareInterface
{
    /**
     * @return array<string, mixed>
     */
    public function outputSchema(): array;
}
