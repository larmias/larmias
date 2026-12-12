<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Facade;

use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Facade\AbstractFacade;
use NeuronAI\MCP\McpClient;
use NeuronAI\Tools\Toolkits\ToolkitInterface;

/**
 * @method static McpClient client(string $name)
 * @method static ToolkitInterface toolkit(string $name)
 * @method static array<int, ToolkitInterface> toolkits(string $agent)
 * @method static array<int, string> names(?string $agent = null)
 * @method static mixed getConfig(?string $key = null, mixed $default = null)
 * @method static void disconnect(?string $name = null)
 * @method static void refresh(?string $name = null)
 * @method static array<string, bool> healthCheck(?string $name = null)
 * @method static bool cancel(string $name, ?int $requestId = null)
 * @method static void setRoots(string $name, array<int, array<string, mixed>> $roots)
 * @method static void onClientRequest(string $name, string $method, callable $handler)
 * @method static null|string instructions(string $name)
 * @method static array<int, array<string, mixed>> resources(string $name)
 * @method static array<int, array<string, mixed>> resourceTemplates(string $name)
 * @method static array<int, array<string, mixed>> readResource(string $name, string $uri)
 * @method static array<int, array<string, mixed>> prompts(string $name)
 * @method static array<string, mixed> getPrompt(string $name, string $prompt, array<string, mixed> $arguments = [])
 */
class Mcp extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return McpManagerInterface::class;
    }
}
