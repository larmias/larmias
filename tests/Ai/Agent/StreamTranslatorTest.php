<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Streaming\StreamTranslator;
use NeuronAI\Chat\Messages\Stream\Chunks\AudioChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ImageChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ReasoningChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolArgumentChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolCallChunk;
use NeuronAI\Chat\Messages\Stream\Chunks\ToolResultChunk;
use NeuronAI\Tools\ToolCall;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class StreamTranslatorTest extends TestCase
{
    public function testTextChunkBecomesDelta(): void
    {
        self::assertSame(
            ['event' => 'delta', 'data' => ['text' => 'hello']],
            StreamTranslator::translate(new TextChunk('msg', 'hello'))
        );
    }

    public function testReasoningChunkBecomesReasoning(): void
    {
        self::assertSame(
            ['event' => 'reasoning', 'data' => ['text' => 'thinking']],
            StreamTranslator::translate(new ReasoningChunk('msg', 'thinking'))
        );
    }

    public function testToolCallChunkStartsToolPhase(): void
    {
        $call = new ToolCall('calculate', 'call_1', ['expression' => '1+1']);

        self::assertSame(
            [
                'event' => 'tool',
                'data' => ['phase' => 'start', 'name' => 'calculate', 'input' => ['expression' => '1+1']],
            ],
            StreamTranslator::translate(new ToolCallChunk('msg', $call))
        );
    }

    public function testToolArgumentChunkStreamsArguments(): void
    {
        self::assertSame(
            [
                'event' => 'tool',
                'data' => ['phase' => 'args', 'name' => 'calculate', 'delta' => '{"expr', 'call_id' => 'call_1'],
            ],
            StreamTranslator::translate(new ToolArgumentChunk('msg', 'calculate', '{"expr', 'call_1'))
        );
    }

    public function testToolResultChunkFinishesToolPhase(): void
    {
        $call = (new ToolCall('calculate', 'call_1'))->setResult(['value' => 2]);

        self::assertSame(
            [
                'event' => 'tool',
                'data' => ['phase' => 'done', 'name' => 'calculate', 'result' => '{"value":2}'],
            ],
            StreamTranslator::translate(new ToolResultChunk($call))
        );
    }

    public function testMediaChunks(): void
    {
        self::assertSame(
            ['event' => 'image', 'data' => ['content' => 'base64-image']],
            StreamTranslator::translate(new ImageChunk('msg', 'base64-image'))
        );

        self::assertSame(
            ['event' => 'audio', 'data' => ['content' => 'base64-audio']],
            StreamTranslator::translate(new AudioChunk('msg', 'base64-audio'))
        );
    }

    public function testUnknownChunkIsIgnored(): void
    {
        self::assertNull(StreamTranslator::translate(new stdClass()));
    }

    public function testStringify(): void
    {
        self::assertSame('text', StreamTranslator::stringify('text'));
        self::assertSame('3', StreamTranslator::stringify(3));
        self::assertSame('null', StreamTranslator::stringify(null));
        self::assertSame('{"a":1}', StreamTranslator::stringify(['a' => 1]));
    }
}
