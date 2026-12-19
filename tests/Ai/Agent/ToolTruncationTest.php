<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\Agent\Tools\TruncatingTool;
use Larmias\Ai\Agent\Tools\TruncatingToolkit;
use Larmias\Config\Config;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\LongResultTool;
use NeuronAI\Tools\Toolkits\AbstractToolkit;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function mb_strlen;
use function sprintf;
use function str_repeat;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class ToolTruncationTest extends TestCase
{
    public function testLongResultIsTruncated(): void
    {
        $resolver = new ToolResolver(new Container(), $this->config(5));

        $tool = $resolver->resolveOne(LongResultTool::class);
        $tool->execute();

        $result = $tool->getResult();

        self::assertStringStartsWith('abcde', $result);
        self::assertStringContainsString('[truncated', $result);
        self::assertStringNotContainsString(LongResultTool::RESULT, $result);
    }

    public function testResultIsKeptWhenTruncationDisabled(): void
    {
        $tool = (new ToolResolver(new Container()))->resolveOne(LongResultTool::class);
        $tool->execute();

        self::assertSame(LongResultTool::RESULT, $tool->getResult());
    }

    public function testToolkitIsWrapped(): void
    {
        $resolver = new ToolResolver(new Container(), $this->config(10));
        $toolkit = $resolver->wrapToolkit(new LongToolkit());

        self::assertInstanceOf(TruncatingToolkit::class, $toolkit);

        $tool = $toolkit->tools()[0];
        self::assertInstanceOf(TruncatingTool::class, $tool);

        $tool->execute();
        self::assertStringContainsString('[truncated', $tool->getResult());
    }

    public function testAlreadyWrappedToolkitIsNotWrappedTwice(): void
    {
        $resolver = new ToolResolver(new Container(), $this->config(10));

        // AgentManager 先 wrapToolkit，getTools() 解析时还会再走一次 wrap
        $toolkit = $resolver->resolve([$resolver->wrapToolkit(new LongToolkit())])[0];
        $tool = $toolkit->tools()[0];

        self::assertInstanceOf(TruncatingTool::class, $tool);
        self::assertNotInstanceOf(TruncatingTool::class, $tool->inner());

        $tool->execute();

        self::assertStringContainsString(
            sprintf('[truncated %d chars]', mb_strlen(LongResultTool::RESULT) - 10),
            $tool->getResult()
        );
    }

    public function testAddedToolsAreWrapped(): void
    {
        $resolver = new ToolResolver(new Container(), $this->config(10));
        $toolkit = $resolver->wrapToolkit(new LongToolkit());

        $toolkit->add(new LongResultTool());
        $tools = $toolkit->tools();

        self::assertInstanceOf(TruncatingTool::class, $tools[1]);
    }

    public function testTruncationResultIsCachedUntilInnerResultChanges(): void
    {
        $inner = new LongResultTool();
        $inner->execute();
        $tool = new CountingTruncatingTool($inner, 10);

        $first = $tool->getResult();
        $second = $tool->getResult();

        self::assertSame($first, $second);
        self::assertSame(1, $tool->calls);

        $inner->setResult(str_repeat('x', 30));
        $third = $tool->getResult();

        self::assertSame(2, $tool->calls);
        self::assertStringContainsString('[truncated 20 chars]', $third);
    }

    protected function config(int $maxChars): Config
    {
        return new Config(['ai' => ['tools' => ['result_max_chars' => $maxChars]]]);
    }
}

class CountingTruncatingTool extends TruncatingTool
{
    public int $calls = 0;

    protected function truncate(string $result): string
    {
        ++$this->calls;

        return parent::truncate($result);
    }
}

class LongToolkit extends AbstractToolkit
{
    public function provide(): array
    {
        return [new LongResultTool()];
    }
}
