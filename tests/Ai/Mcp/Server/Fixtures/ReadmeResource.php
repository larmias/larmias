<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpResourceHandlerInterface;
use Larmias\Ai\Mcp\Server\Message\ResourceDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceResult;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;

use function basename;
use function str_starts_with;

class ReadmeResource implements McpResourceHandlerInterface
{
    public function resources(): array
    {
        return [
            new ResourceDefinition('file:///readme', 'README', 'Project readme.', 'text/plain'),
        ];
    }

    public function templates(): array
    {
        return [
            new ResourceTemplate('file:///logs/{name}', 'Logs', 'Log files.', 'text/plain'),
        ];
    }

    public function read(string $uri): ResourceResult
    {
        if ($uri === 'file:///readme') {
            return ResourceResult::text($uri, 'hello resource', 'text/plain');
        }

        if (str_starts_with($uri, 'file:///logs/')) {
            return ResourceResult::text($uri, 'log: ' . basename($uri), 'text/plain');
        }

        throw new AiException('Resource not found.', ErrorCode::RESOURCE_NOT_FOUND);
    }
}
