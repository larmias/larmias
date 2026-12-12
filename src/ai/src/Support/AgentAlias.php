<?php

declare(strict_types=1);

namespace Larmias\Ai\Support;

use Larmias\Contracts\ConfigInterface;

use function is_array;

/**
 * Agent 标识解析：允许直接用类名装配 Agent，同时仍能命中别名下的 mcp / skills 配置。
 */
final class AgentAlias
{
    public static function resolve(ConfigInterface $config, string $name): string
    {
        if ($config->get('ai.agents.' . $name) !== null) {
            return $name;
        }

        foreach ((array) $config->get('ai.agents', []) as $alias => $settings) {
            if (is_array($settings) && ($settings['class'] ?? null) === $name) {
                return (string) $alias;
            }
        }

        return $name;
    }
}
