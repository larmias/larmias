<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Tools;

use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use NeuronAI\Tools\Toolkits\ToolkitVisibilityInterface;

/**
 * 工具包截断装饰器：逐个包装内部工具，指南与可见性保持透传.
 */
class TruncatingToolkit implements ToolkitInterface, ToolkitVisibilityInterface
{
    public function __construct(protected ToolkitInterface $toolkit, protected int $maxChars)
    {
    }

    /**
     * 被包装的工具包，重复声明检查需要拿到真实类名.
     */
    public function inner(): ToolkitInterface
    {
        return $this->toolkit;
    }

    public function guidelines(): ?string
    {
        return $this->toolkit->guidelines();
    }

    public function tools(): array
    {
        $tools = [];

        foreach ($this->toolkit->tools() as $tool) {
            $tools[] = $tool instanceof TruncatingTool ? $tool : new TruncatingTool($tool, $this->maxChars);
        }

        return $tools;
    }

    public function exclude(array $classes): ToolkitInterface
    {
        return new self($this->toolkit->exclude($classes), $this->maxChars);
    }

    public function only(array $classes): ToolkitInterface
    {
        return new self($this->toolkit->only($classes), $this->maxChars);
    }

    public function with(string $class, callable $callback): ToolkitInterface
    {
        return new self($this->toolkit->with($class, $callback), $this->maxChars);
    }

    public function add(ToolInterface ...$tools): ToolkitInterface
    {
        $wrapped = [];

        foreach ($tools as $tool) {
            $wrapped[] = $tool instanceof TruncatingTool ? $tool : new TruncatingTool($tool, $this->maxChars);
        }

        $this->toolkit->add(...$wrapped);

        return $this;
    }

    public function visible(bool $visible): ToolkitInterface
    {
        if ($this->toolkit instanceof ToolkitVisibilityInterface) {
            $this->toolkit->visible($visible);
        }

        return $this;
    }

    public function isVisible(): bool
    {
        return ! $this->toolkit instanceof ToolkitVisibilityInterface || $this->toolkit->isVisible();
    }
}
