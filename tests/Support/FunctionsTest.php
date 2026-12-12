<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Contracts\DotEnvInterface;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use stdClass;
use Throwable;

use function Larmias\Support\class_basename;
use function Larmias\Support\class_has_implement;
use function Larmias\Support\env;
use function Larmias\Support\format_exception;
use function Larmias\Support\invoke;
use function Larmias\Support\is_empty;
use function Larmias\Support\make;
use function Larmias\Support\msleep;
use function Larmias\Support\println;
use function Larmias\Support\tap;
use function Larmias\Support\throw_if;
use function Larmias\Support\throw_unless;
use function Larmias\Support\value;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FunctionsTest extends TestCase
{
    public function testMake(): void
    {
        $this->assertInstanceOf(stdClass::class, make(stdClass::class));
        $this->assertInstanceOf(FunctionsFixture::class, make(FunctionsFixture::class, ['name' => 'larmias']));
        $this->assertNotSame(make(stdClass::class), make(stdClass::class, [], true));
    }

    public function testInvoke(): void
    {
        $this->assertSame(5, invoke(static fn (int $a, int $b) => $a + $b, [2, 3]));
        $this->assertSame('larmias', invoke(static fn (string $name) => $name, ['name' => 'larmias']));
    }

    public function testEnv(): void
    {
        $dotenv = make(DotEnvInterface::class);
        $names = [
            'LARMIAS_SUPPORT_STRING',
            'LARMIAS_SUPPORT_TRUE',
            'LARMIAS_SUPPORT_NULL',
        ];

        try {
            $dotenv->set([
                'LARMIAS_SUPPORT_STRING' => 'value',
                'LARMIAS_SUPPORT_TRUE' => 'true',
                'LARMIAS_SUPPORT_NULL' => 'null',
            ]);

            $this->assertSame('value', env('LARMIAS_SUPPORT_STRING'));
            $this->assertTrue(env('LARMIAS_SUPPORT_TRUE'));
            $this->assertNull(env('LARMIAS_SUPPORT_NULL'));
            $this->assertSame('fallback', env('LARMIAS_SUPPORT_MISSING', 'fallback'));
        } finally {
            foreach ($names as $name) {
                putenv($name);
                unset($_ENV[$name]);
            }
        }
    }

    public function testPrintln(): void
    {
        ob_start();
        println('hello %s', 'world');
        $output = ob_get_clean();

        $this->assertSame('hello world' . PHP_EOL, $output);
    }

    public function testFormatException(): void
    {
        $exception = new RuntimeException('oops', 5);

        $message = format_exception($exception, false);
        $this->assertStringContainsString('oops', $message);
        $this->assertStringContainsString('RuntimeException(code:5)', $message);
        $this->assertStringNotContainsString('[StackTrace]', $message);

        $this->assertStringContainsString('[StackTrace]', format_exception($exception));
    }

    public function testIsEmpty(): void
    {
        $this->assertTrue(is_empty(null));
        $this->assertTrue(is_empty(''));
        $this->assertTrue(is_empty([]));
        $this->assertFalse(is_empty(0));
        $this->assertFalse(is_empty('0'));
        $this->assertFalse(is_empty([0]));
    }

    public function testThrowIf(): void
    {
        throw_if(false, RuntimeException::class, 'no throw');
        $this->assertTrue(true);

        try {
            throw_if(true, RuntimeException::class, 'thrown');
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame('thrown', $e->getMessage());
        }

        $exception = new RuntimeException('instance');
        try {
            throw_if(true, $exception);
            $this->fail('Expected exception was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertSame($exception, $e);
        }
    }

    public function testThrowUnless(): void
    {
        throw_unless(true, RuntimeException::class, 'no throw');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('thrown');
        throw_unless(false, RuntimeException::class, 'thrown');
    }

    public function testTapAndValue(): void
    {
        $tapped = null;
        $this->assertSame('value', tap('value', static function ($value) use (&$tapped) {
            $tapped = $value;
        }));
        $this->assertSame('value', $tapped);
        $this->assertSame('value', tap('value'));

        $this->assertSame('plain', value('plain'));
        $this->assertSame('computed', value(static fn (string $prefix) => $prefix . 'puted', 'com'));
    }

    public function testClassHelpers(): void
    {
        $this->assertSame('FunctionsFixture', class_basename(FunctionsFixture::class));
        $this->assertSame('FunctionsFixture', class_basename(new FunctionsFixture('x')));
        $this->assertSame('stdClass', class_basename(stdClass::class));
        $this->assertTrue(class_has_implement(RuntimeException::class, Throwable::class));
        $this->assertFalse(class_has_implement(stdClass::class, Throwable::class));
    }

    public function testMsleep(): void
    {
        $start = microtime(true);
        msleep(10);

        $this->assertGreaterThanOrEqual(0.005, microtime(true) - $start);
    }
}

class FunctionsFixture
{
    public function __construct(public string $name = 'default')
    {
    }
}
