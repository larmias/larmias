<?php

declare(strict_types=1);

namespace LarmiasTest\Log;

use Larmias\Log\Formatter\LineFormatter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Stringable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FormatterTest extends TestCase
{
    public function testDefaultFormat(): void
    {
        $line = (new LineFormatter())->format('hello', 'app', 'info', ['id' => 1]);

        $this->assertStringContainsString('[app.info]', $line);
        $this->assertStringContainsString('hello', $line);
        $this->assertStringContainsString("'id' => 1", $line);
        $this->assertMatchesRegularExpression('/\[\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\]/', $line);
        $this->assertStringEndsWith(PHP_EOL, $line);
    }

    public function testContextInterpolationAndCustomFormat(): void
    {
        $formatter = new LineFormatter([
            'format' => '{level}:{message}',
            'date_format' => 'Y',
        ]);

        $this->assertSame('info:hello larmias', $formatter->format('hello {name}', 'app', 'info', ['name' => 'larmias']));
        $this->assertSame('warning:plain', $formatter->format('plain', 'app', 'warning'));
    }

    public function testStringableMessage(): void
    {
        $formatter = new LineFormatter(['format' => '{message}']);
        $message = new class implements Stringable {
            public function __toString(): string
            {
                return 'stringable';
            }
        };

        $this->assertSame('stringable', $formatter->format($message, 'app', 'debug'));
    }
}
