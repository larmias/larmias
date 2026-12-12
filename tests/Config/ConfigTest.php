<?php

declare(strict_types=1);

namespace LarmiasTest\Config;

use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ConfigTest extends TestCase
{
    private Config $config;

    protected function setUp(): void
    {
        $this->config = new Config([
            'app' => [
                'name' => 'test-app',
                'debug' => true,
            ],
            'database' => [
                'host' => 'localhost',
                'port' => 3306,
            ],
            'features' => ['feature1', 'feature2'],
        ]);
    }

    public function testHas()
    {
        $this->assertTrue($this->config->has('app.name'));
        $this->assertTrue($this->config->has('database.host'));
        $this->assertFalse($this->config->has('nonexistent.key'));
        $this->assertTrue($this->config->has('features'));
        $this->assertFalse($this->config->has('features.10'));
    }

    public function testSetWithKeyAndValue()
    {
        $this->config->set('new.key', 'new_value');
        $this->assertEquals('new_value', $this->config->get('new.key'));

        // 测试覆盖现有值
        $this->config->set('app.name', 'new-app');
        $this->assertEquals('new-app', $this->config->get('app.name'));
    }

    public function testSetWithArray()
    {
        $this->config->set([
            'new.key1' => 'value1',
            'new.key2' => 'value2',
        ]);

        $this->assertEquals('value1', $this->config->get('new.key1'));
        $this->assertEquals('value2', $this->config->get('new.key2'));
    }

    public function testGet()
    {
        $this->assertEquals('test-app', $this->config->get('app.name'));
        $this->assertTrue($this->config->get('app.debug'));
        $this->assertEquals('localhost', $this->config->get('database.host'));
        $this->assertEquals(3306, $this->config->get('database.port'));

        // 测试获取不存在的键，返回默认值
        $this->assertEquals('default', $this->config->get('nonexistent.key', 'default'));

        // 测试获取整个数组
        $this->assertEquals([
            'name' => 'test-app',
            'debug' => true,
        ], $this->config->get('app'));

        // 测试获取整个配置
        $this->assertEquals($this->config->all(), $this->config->get());
    }

    public function testPush()
    {
        $this->config->push('features', 'feature3');
        $expected = ['feature1', 'feature2', 'feature3'];
        $this->assertEquals($expected, $this->config->get('features'));

        // 测试向不存在的键推送
        $this->config->push('new_array', 'first_item');
        $this->assertEquals(['first_item'], $this->config->get('new_array'));
    }

    public function testAll()
    {
        $expected = [
            'app' => [
                'name' => 'test-app',
                'debug' => true,
            ],
            'database' => [
                'host' => 'localhost',
                'port' => 3306,
            ],
            'features' => ['feature1', 'feature2'],
        ];
        $this->assertEquals($expected, $this->config->all());
    }

    public function testArrayAccessOffsetExists()
    {
        $this->assertTrue(isset($this->config['app.name']));
        $this->assertFalse(isset($this->config['nonexistent.key']));
        $this->assertTrue(isset($this->config['database']));
    }

    public function testArrayAccessOffsetGet()
    {
        $this->assertEquals('test-app', $this->config['app.name']);
        $this->assertTrue($this->config['app.debug']);
        $this->assertEquals('localhost', $this->config['database.host']);
    }

    public function testArrayAccessOffsetSet()
    {
        $this->config['new.key'] = 'new_value';
        $this->assertEquals('new_value', $this->config->get('new.key'));

        $this->config['app.name'] = 'modified-app';
        $this->assertEquals('modified-app', $this->config->get('app.name'));
    }

    public function testArrayAccessOffsetUnset()
    {
        unset($this->config['app.name']);
        $this->assertFalse($this->config->has('app.name'));

        // 验证其他值未受影响
        $this->assertTrue($this->config->has('app.debug'));
        $this->assertTrue($this->config->get('app.debug'));
    }

    public function testLoadPhpFile()
    {
        // 创建临时 PHP 配置文件
        $tempFile = tempnam(sys_get_temp_dir(), 'config_test') . '.php';
        file_put_contents($tempFile, "<?php\nreturn ['test' => 'php_value'];\n");

        $result = $this->config->load($tempFile, 'test');
        $this->assertEquals(['test' => 'php_value'], $result['test']);
        unlink($tempFile);
    }

    public function testLoadJsonFile()
    {
        // 创建临时 JSON 配置文件
        $tempFile = tempnam(sys_get_temp_dir(), 'config_test') . '.json';
        file_put_contents($tempFile, '{"test": "json_value", "number": 123}');

        $result = $this->config->load($tempFile);
        $expected = ['test' => 'json_value', 'number' => 123];
        $this->assertEquals($expected, $result[pathinfo($tempFile, PATHINFO_FILENAME)]);

        unlink($tempFile);
    }

    public function testLoadIniFile()
    {
        // 创建临时 INI 配置文件
        $tempFile = tempnam(sys_get_temp_dir(), 'config_test') . '.ini';
        file_put_contents($tempFile, "test=ini_value\nnumber=123");

        $result = $this->config->load($tempFile);
        $expected = ['test' => 'ini_value', 'number' => 123];
        $this->assertEquals($expected, $result[pathinfo($tempFile, PATHINFO_FILENAME)]);

        unlink($tempFile);
    }

    public function testLoadYamlFile()
    {
        // 创建临时 YAML 配置文件
        $tempFile = tempnam(sys_get_temp_dir(), 'config_test') . '.yaml';
        file_put_contents($tempFile, "test: yaml_value\nnumber: 123");

        // 检查是否有 yaml 扩展
        if (function_exists('yaml_parse_file')) {
            $result = $this->config->load($tempFile);
            $expected = ['test' => 'yaml_value', 'number' => 123];
            $this->assertEquals($expected, $result[pathinfo($tempFile, PATHINFO_FILENAME)]);
        } else {
            // 如果没有 yaml 扩展，测试会跳过加载内容，但仍会测试键的设置
            $result = $this->config->load($tempFile);
            $this->assertArrayHasKey(pathinfo($tempFile, PATHINFO_FILENAME), $result);
        }

        unlink($tempFile);
    }

    public function testLoadUnsupportedFile()
    {
        // 创建临时 TXT 文件（不支持的格式）
        $tempFile = tempnam(sys_get_temp_dir(), 'config_test') . '.txt';
        file_put_contents($tempFile, 'unsupported format');

        $result = $this->config->load($tempFile);
        $this->assertEquals([], $result[pathinfo($tempFile, PATHINFO_FILENAME)]);

        unlink($tempFile);
    }

    public function testDeepNestedConfig()
    {
        $this->config->set('nested.level1.level2.level3', 'deep_value');
        $this->assertEquals('deep_value', $this->config->get('nested.level1.level2.level3'));

        $nested = $this->config->get('nested.level1');
        $this->assertEquals(['level2' => ['level3' => 'deep_value']], $nested);
    }

    public function testSetNullValue()
    {
        $this->config->set('null.value', null);
        $this->assertNull($this->config->get('null.value'));
        $this->assertTrue($this->config->has('null.value'));
    }

    public function testGetWithComplexDefault()
    {
        $default = ['default' => 'value', 'nested' => ['key' => 'val']];
        $result = $this->config->get('nonexistent.key', $default);
        $this->assertEquals($default, $result);
    }

    public function testPushReplacesScalarValue(): void
    {
        $this->config->set('scalar', 'value');
        $this->assertSame(['first'], $this->config->push('scalar', 'first')['scalar']);
        $this->assertSame(['first', 'second'], $this->config->push('scalar', 'second')['scalar']);
    }

    public function testSetWithNumericKey(): void
    {
        $result = $this->config->set([0 => 'zero', 1 => 'one']);

        $this->assertSame('zero', $result[0]);
        $this->assertSame('one', $result[1]);
    }

    public function testLoadMissingFileStoresEmptyArray(): void
    {
        $result = $this->config->load(sys_get_temp_dir() . '/missing-config-' . uniqid() . '.php');

        $this->assertContains([], $result);
        $this->assertSame([], end($result));
    }

    public function testLoadInvalidJsonStoresEmptyArray(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'config-invalid-') . '.json';
        file_put_contents($path, '{invalid json');

        try {
            $result = $this->config->load($path, 'invalid');
            $this->assertSame([], $result['invalid']);
        } finally {
            unlink($path);
        }
    }

    public function testConfigHelper(): void
    {
        $container = ApplicationContext::getContainer();
        /** @var ConfigInterface $original */
        $original = $container->get(ConfigInterface::class);

        try {
            $container->bind(ConfigInterface::class, $this->config);

            $this->assertSame($this->config, \Larmias\Config\config());
            $this->assertSame('test-app', \Larmias\Config\config('app.name'));
            $this->assertSame('fallback', \Larmias\Config\config('missing', 'fallback'));
            $this->assertTrue(\Larmias\Config\config('?app.name'));
            $this->assertFalse(\Larmias\Config\config('?missing.key'));
            $this->assertSame(1, \Larmias\Config\config(['bulk' => 1])['bulk']);
        } finally {
            $container->bind(ConfigInterface::class, $original);
        }
    }
}
