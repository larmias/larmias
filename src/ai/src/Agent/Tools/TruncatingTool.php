<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Tools;

use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\ToolOutput;
use NeuronAI\Tools\ToolPropertyInterface;

use function mb_strlen;
use function mb_substr;
use function sprintf;

/**
 * 工具结果截断装饰器：把过长的文本结果裁掉并标注，避免单次输出打满上下文.
 *
 * ToolOutput（多模态结果）不做截断，保持原样交给模型。
 */
class TruncatingTool implements ToolInterface
{
    /**
     * 缓存最近一次截断结果：同一个原始值重复读取时不再重新截断.
     *
     * @var null|array{raw: string, result: string}
     */
    private ?array $truncated = null;

    public function __construct(protected ToolInterface $tool, protected int $maxChars)
    {
    }

    /**
     * 被包装的工具，重复声明检查需要拿到真实类名.
     */
    public function inner(): ToolInterface
    {
        return $this->tool;
    }

    public function getName(): string
    {
        return $this->tool->getName();
    }

    public function setName(string $name): ToolInterface
    {
        $this->tool->setName($name);

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->tool->getDescription();
    }

    public function setDescription(?string $description): ToolInterface
    {
        $this->tool->setDescription($description);

        return $this;
    }

    public function addProperty(ToolPropertyInterface $property): ToolInterface
    {
        $this->tool->addProperty($property);

        return $this;
    }

    public function getProperties(): array
    {
        return $this->tool->getProperties();
    }

    public function getRequiredProperties(): array
    {
        return $this->tool->getRequiredProperties();
    }

    public function getInputSchema(): array
    {
        return $this->tool->getInputSchema();
    }

    /**
     * @return array<string, mixed>
     */
    public function getParameters(): array
    {
        return $this->tool->getParameters();
    }

    /**
     * @return array<string, mixed>
     */
    public function getInputs(): array
    {
        return $this->tool->getInputs();
    }

    public function getInput(string $key): mixed
    {
        return $this->tool->getInput($key);
    }

    /**
     * @param array<string, mixed> $inputs
     */
    public function setInputs(array $inputs): ToolInterface
    {
        $this->tool->setInputs($inputs);

        return $this;
    }

    public function getCallId(): ?string
    {
        return $this->tool->getCallId();
    }

    public function setCallId(string $callId): ToolInterface
    {
        $this->tool->setCallId($callId);

        return $this;
    }

    public function hasResult(): bool
    {
        return $this->tool->hasResult();
    }

    public function getResult(): string|ToolOutput
    {
        $result = $this->tool->getResult();

        if ($result instanceof ToolOutput) {
            return $result;
        }

        if ($this->truncated !== null && $this->truncated['raw'] === $result) {
            return $this->truncated['result'];
        }

        $truncated = $this->truncate($result);
        $this->truncated = ['raw' => $result, 'result' => $truncated];

        return $truncated;
    }

    public function setResult(mixed $result): ToolInterface
    {
        $this->tool->setResult($result);

        return $this;
    }

    public function getMaxRuns(): ?int
    {
        return $this->tool->getMaxRuns();
    }

    public function setMaxRuns(int $tries): ToolInterface
    {
        $this->tool->setMaxRuns($tries);

        return $this;
    }

    public function visible(bool $visible): ToolInterface
    {
        $this->tool->visible($visible);

        return $this;
    }

    public function isVisible(): bool
    {
        return $this->tool->isVisible();
    }

    public function getRunKey(): string
    {
        return $this->tool->getRunKey();
    }

    public function execute(): void
    {
        $this->tool->execute();
    }

    public function requiresApproval(): bool|string
    {
        return $this->tool->requiresApproval();
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->tool->jsonSerialize();
    }

    protected function truncate(string $result): string
    {
        $length = mb_strlen($result);

        if ($this->maxChars <= 0 || $length <= $this->maxChars) {
            return $result;
        }

        return mb_substr($result, 0, $this->maxChars) . sprintf(
            "\n…[truncated %d chars]",
            $length - $this->maxChars
        );
    }
}
