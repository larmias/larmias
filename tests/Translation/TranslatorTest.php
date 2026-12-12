<?php

declare(strict_types=1);

namespace LarmiasTest\Translation;

use Closure;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Translation\Translator;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TranslatorTest extends TestCase
{
    private Translator $translator;

    protected function setUp(): void
    {
        $this->translator = $this->createTranslator([
            'locale' => 'en_US',
            'fallback_locale' => 'zh_CN',
            'path' => __DIR__ . '/lang',
        ]);
    }

    public function testConstruct(): void
    {
        $this->assertEquals('en_US', $this->translator->getLocale());
        $this->assertEquals('zh_CN', $this->translator->getFallbackLocale());
    }

    public function testTrans(): void
    {
        $tempDir = sys_get_temp_dir();
        $langDir = $tempDir . '/test_lang';
        if (! is_dir($langDir)) {
            mkdir($langDir, 0755, true);
        }

        $enFile = $langDir . '/en_US.php';
        file_put_contents($enFile, '<?php return ["hello" => "Hello", "greeting" => "Hello, {name}!"];');

        $translator = $this->createTranslator([
            'locale' => 'en_US',
            'fallback_locale' => 'zh_CN',
            'path' => $tempDir . '/test_lang',
        ]);

        $this->assertEquals('Hello', $translator->trans('hello'));
        $this->assertEquals('Hello, John!', $translator->trans('greeting', ['name' => 'John']));

        // 清理临时文件
        unlink($enFile);
        rmdir($langDir);
    }

    public function testTransWithFallback(): void
    {
        $tempDir = sys_get_temp_dir();
        $langDir = $tempDir . '/test_lang_fallback';
        if (! is_dir($langDir)) {
            mkdir($langDir, 0755, true);
        }

        $zhFile = $langDir . '/zh_CN.php';
        file_put_contents($zhFile, '<?php return ["fallback" => "回退文本"];');

        $translator = $this->createTranslator([
            'locale' => 'en_US',
            'fallback_locale' => 'zh_CN',
            'path' => $tempDir . '/test_lang_fallback',
        ]);

        // 测试回退到默认语言
        $this->assertEquals('回退文本', $translator->trans('fallback'));

        // 清理临时文件
        unlink($zhFile);
        rmdir($langDir);
    }

    public function testLoad(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'lang_test') . '.php';
        file_put_contents($tempFile, '<?php return ["test_key" => "test_value"];');

        $result = $this->translator->load($tempFile, 'en_US');

        $this->assertArrayHasKey('test_key', $result);
        $this->assertEquals('test_value', $result['test_key']);

        unlink($tempFile);
    }

    public function testLoadWithGroupName(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'lang_test') . '.php';
        file_put_contents($tempFile, '<?php return ["test_key" => "test_value"];');

        $result = $this->translator->load($tempFile, 'en_US', 'group1');

        $this->assertArrayHasKey('group1', $result);
        $this->assertArrayHasKey('test_key', $result['group1']);
        $this->assertEquals('test_value', $result['group1']['test_key']);

        unlink($tempFile);
    }

    public function testLoadMultipleFiles(): void
    {
        $tempFile1 = tempnam(sys_get_temp_dir(), 'lang_test1') . '.php';
        file_put_contents($tempFile1, '<?php return ["key1" => "value1"];');

        $tempFile2 = tempnam(sys_get_temp_dir(), 'lang_test2') . '.php';
        file_put_contents($tempFile2, '<?php return ["key2" => "value2"];');

        $result = $this->translator->load([$tempFile1, $tempFile2], 'en_US');

        $this->assertArrayHasKey('key1', $result);
        $this->assertArrayHasKey('key2', $result);
        $this->assertEquals('value1', $result['key1']);
        $this->assertEquals('value2', $result['key2']);

        unlink($tempFile1);
        unlink($tempFile2);
    }

    public function testHas(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'lang_test') . '.php';
        file_put_contents($tempFile, '<?php return ["exists_key" => "exists_value"];');

        $this->translator->load($tempFile, 'en_US');

        $this->assertTrue($this->translator->has('exists_key'));
        $this->assertFalse($this->translator->has('nonexistent_key'));

        unlink($tempFile);
    }

    public function testGetFallbackLocale(): void
    {
        $this->assertEquals('zh_CN', $this->translator->getFallbackLocale());
    }

    public function testSetFallbackLocale(): void
    {
        $this->translator->setFallbackLocale('de_DE');
        $this->assertEquals('de_DE', $this->translator->getFallbackLocale());
    }

    public function testTransWithVariables(): void
    {
        $tempFile = sys_get_temp_dir() . '/en_US.php';
        file_put_contents($tempFile, '<?php return ["welcome" => "Welcome {name}, you have {count} messages"];');
        $translator = $this->createTranslator([
            'locale' => 'en_US',
            'fallback_locale' => 'zh_CN',
            'path' => sys_get_temp_dir(),
        ]);

        $result = $translator->trans('welcome', ['name' => 'John', 'count' => 5]);
        $this->assertEquals('Welcome John, you have 5 messages', $result);

        unlink($tempFile);
    }

    public function testLocaleStoredInContext(): void
    {
        $context = new ArrayTranslatorContext();
        $config = Mockery::mock(ConfigInterface::class);
        $config->shouldReceive('get')->with('translation', [])->andReturn([
            'locale' => 'en_US',
            'fallback_locale' => 'zh_CN',
        ]);

        $translator = new Translator($context, $config);
        $this->assertSame('en_US', $translator->getLocale());

        $translator->setLocale('fr_FR');
        $this->assertSame('fr_FR', $translator->getLocale());
        $this->assertSame('fr_FR', $context->get($translator->getLocaleContextKey()));
    }

    public function testParseExtensionlessFileReturnsEmptyArray(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lang-no-ext-');
        file_put_contents($path, 'plain text');

        try {
            $method = new ReflectionMethod(Translator::class, 'parse');
            $this->assertSame([], $method->invoke($this->translator, $path));
        } finally {
            unlink($path);
        }
    }

    protected function createTranslator(array $data): Translator
    {
        $context = Mockery::mock(ContextInterface::class);
        $config = Mockery::mock(ConfigInterface::class);

        $config->shouldReceive('get')->with('translation', [])->andReturn($data);
        $context->shouldReceive('get')->andReturn(null);
        return new Translator($context, $config);
    }
}

class ArrayTranslatorContext implements ContextInterface
{
    public array $items = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->items[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        return $this->items[$id] = $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        return $this->items[$id] ??= $closure();
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->items[$id]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->items[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }
}
