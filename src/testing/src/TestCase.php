<?php

declare(strict_types=1);

namespace Larmias\Testing;

use PHPUnit\Framework\TestCase as BaseTestCase;

/**
 * 测试基类：提供与运行引擎无关的通用门禁能力。
 *
 * 框架自身测试可在 LarmiasTest\TestCase 中继承本类，补充容器、应用实例等内部集成能力。
 */
abstract class TestCase extends BaseTestCase
{
    /**
     * 要求当前测试运行在指定引擎下，否则跳过.
     */
    protected function requireEngine(string $engine): void
    {
        $current = Engine::name();
        if ($current !== $engine) {
            $this->markTestSkipped(sprintf('This test requires engine "%s", current is "%s".', $engine, $current ?? 'unknown'));
        }
    }

    /**
     * 要求当前测试运行在引擎进程中，否则跳过.
     */
    protected function requireEngineProcess(): void
    {
        $current = Engine::name();
        if ($current === null || $current === 'none') {
            $this->markTestSkipped('This test requires an engine process (use --engine=swoole|workerman).');
        }
    }

    /**
     * 要求加载指定扩展，否则跳过.
     */
    protected function requireExtension(string $extension): void
    {
        if (! extension_loaded($extension)) {
            $this->markTestSkipped(sprintf('Extension "%s" is required.', $extension));
        }
    }
}
