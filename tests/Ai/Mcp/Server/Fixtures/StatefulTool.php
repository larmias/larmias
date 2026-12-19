<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Agent\Tools\Tool;
use NeuronAI\Tools\PropertyType;
use NeuronAI\Tools\ToolProperty;

/**
 * 有状态的 AI 工具夹具：记录构造次数并回显入参。
 */
class StatefulTool extends Tool
{
    public static int $instances = 0;

    protected string $name = 'stateful';

    protected ?string $description = 'Echo the provided text.';

    public function __construct()
    {
        ++self::$instances;
    }

    public function __invoke(string $text = ''): string
    {
        return $text;
    }

    protected function properties(): array
    {
        return [
            ToolProperty::make(
                name: 'text',
                type: PropertyType::STRING,
                description: 'Text to echo',
                required: true,
            ),
        ];
    }
}
