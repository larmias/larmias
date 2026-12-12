<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\Reflection\DocGenerator;
use Larmias\Support\Reflection\ReflectUtil;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ReflectionTest extends TestCase
{
    public function testGetAllClassesInFile(): void
    {
        $classes = ReflectUtil::getAllClassesInFile(__DIR__ . '/ProtocolHandlerTest.php');

        $this->assertContains('LarmiasTest\Support\ProtocolHandlerTest', $classes);
    }

    public function testCheckFileSyntax(): void
    {
        $valid = $this->tempFile('valid.php');
        file_put_contents($valid, '<?php return 1;');

        $this->assertNull(ReflectUtil::checkFileSyntax($valid));
        $this->assertNull(ReflectUtil::checkFileSyntax($this->tempFile('not-exists.php')));
    }

    public function testCheckFileSyntaxError(): void
    {
        $invalid = $this->tempFile('syntax_err.php');
        file_put_contents($invalid, '<?php echo "unclosed');

        $error = ReflectUtil::checkFileSyntax($invalid);

        $this->assertIsString($error);
        $this->assertStringContainsString($invalid, $error);
    }

    public function testDocGenerate(): void
    {
        $docs = DocGenerator::generateClassMethodDocs(DocFixture::class);

        $this->assertStringStartsWith('/**', $docs);
        $this->assertStringEndsWith(" */\n", $docs);
        $this->assertStringContainsString('@method static string staticMethod(string $name)', $docs);
        $this->assertStringContainsString('@method int instanceMethod(int $number = 1)', $docs);
        $this->assertStringNotContainsString('__construct', $docs);
        $this->assertStringNotContainsString('hiddenMethod', $docs);
    }
}

class DocFixture
{
    public function __construct(private string $name = 'default')
    {
    }

    public static function staticMethod(string $name): string
    {
        return $name;
    }

    public function instanceMethod(int $number = 1): int
    {
        return $number;
    }

    private function hiddenMethod(): void
    {
    }
}
