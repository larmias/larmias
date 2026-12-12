<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpResourceHandlerInterface;
use Larmias\Ai\Mcp\Server\Message\ResourceResult;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;

/**
 * 只提供资源模板、不带静态资源的 fixture，用于验证模板匹配。
 */
class TemplatedResource implements McpResourceHandlerInterface
{
    public function resources(): array
    {
        return [];
    }

    public function templates(): array
    {
        return [
            new ResourceTemplate(
                'file:///files/{+path}',
                'Files',
                'Nested files.',
                'text/plain',
                static fn (string $argument, string $value): array => ['a.txt', 'b.txt', 'c.log']
            ),
            new ResourceTemplate('file:///a.b/{id}', 'Dotted', 'Literal dot test.', 'text/plain'),
            new ResourceTemplate('file:///users/{id}/avatar', 'Avatar', 'Two variables.', 'text/plain'),
        ];
    }

    public function read(string $uri): ResourceResult
    {
        return ResourceResult::text($uri, 'templated: ' . $uri, 'text/plain');
    }
}
