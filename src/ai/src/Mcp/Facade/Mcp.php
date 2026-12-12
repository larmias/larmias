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
 */
class Mcp extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return McpManagerInterface::class;
    }
}
