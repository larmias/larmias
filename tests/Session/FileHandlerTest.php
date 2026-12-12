<?php

declare(strict_types=1);

namespace LarmiasTest\Session;

use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use Larmias\Session\Handler\FileHandler;
use Larmias\Support\FileSystem;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class FileHandlerTest extends TestCase
{
    private ContainerInterface $container;

    private FileHandler $handler;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->container = new Container();
        $this->tempDir = sys_get_temp_dir() . '/session_test_' . uniqid();
        mkdir($this->tempDir, 0755, true);

        $config = [
            'path' => $this->tempDir,
            'expire' => 3600,
            'prefix' => 'test',
            'data_compress' => false,
            'gc_probability' => 0, // 关闭随机垃圾回收以便测试
            'gc_divisor' => 100,
        ];

        $this->handler = new FileHandler($this->container, $config);
    }

    protected function tearDown(): void
    {
        $fileSystem = new FileSystem();
        $fileSystem->deleteDirectory($this->tempDir, true);
    }

    public function testInitialize(): void
    {
        $config = [
            'path' => '',
            'expire' => 3600,
        ];

        $handler = new FileHandler($this->container, $config);

        $reflection = new ReflectionClass($handler);
        $configProperty = $reflection->getProperty('config');
        $configProperty->setAccessible(true);
        $currentConfig = $configProperty->getValue($handler);

        $this->assertNotEmpty($currentConfig['path']);
        $this->assertEquals(3600, $currentConfig['expire']);
    }

    public function testOpen(): void
    {
        $this->assertTrue($this->handler->open('/tmp', 'test_session'));
    }

    public function testWriteAndRead(): void
    {
        $sessionId = 'test_session_id';
        $sessionData = 'test_data_content';

        $result = $this->handler->write($sessionId, $sessionData);
        $this->assertTrue($result);

        $readData = $this->handler->read($sessionId);
        $this->assertEquals($sessionData, $readData);
    }

    public function testDataCompression(): void
    {
        $config = [
            'path' => $this->tempDir,
            'expire' => 3600,
            'prefix' => 'test',
            'data_compress' => true,
            'gc_probability' => 0,
            'gc_divisor' => 100,
        ];

        $compressedHandler = new FileHandler($this->container, $config);

        $sessionId = 'test_compressed_session_id';
        $sessionData = 'test_data_for_compression';

        $result = $compressedHandler->write($sessionId, $sessionData);
        $this->assertTrue($result);

        $readData = $compressedHandler->read($sessionId);
        $this->assertEquals($sessionData, $readData);
    }

    public function testDestroy(): void
    {
        $sessionId = 'test_destroy_session_id';
        $sessionData = 'test_data_to_be_destroyed';

        // 先写入数据
        $this->handler->write($sessionId, $sessionData);

        // 确认数据存在
        $readData = $this->handler->read($sessionId);
        $this->assertEquals($sessionData, $readData);

        // 删除会话
        $result = $this->handler->destroy($sessionId);
        $this->assertTrue($result);

        // 确认数据已被删除
        $readDataAfterDestroy = $this->handler->read($sessionId);
        $this->assertEquals('', $readDataAfterDestroy);
    }

    public function testGc(): void
    {
        $sessionId1 = 'expired_session_1';
        $sessionId2 = 'expired_session_2';
        $sessionData = 'expired_data';

        // 写入会话数据
        $this->handler->write($sessionId1, $sessionData);
        $this->handler->write($sessionId2, $sessionData);

        // 修改文件修改时间为过去，使其过期
        $file1 = $this->tempDir . '/test/sess_' . $sessionId1;
        $file2 = $this->tempDir . '/test/sess_' . $sessionId2;

        touch($file1, time() - 3601); // 超过默认1小时过期时间
        touch($file2, time() - 3601);

        // 执行垃圾回收
        $result = $this->handler->gc(3600);

        $this->assertGreaterThanOrEqual(0, $result);

        // 确认过期文件已被删除
        $this->assertFalse(file_exists($file1));
        $this->assertFalse(file_exists($file2));
    }

    public function testExpiredSession(): void
    {
        $config = [
            'path' => $this->tempDir,
            'expire' => 1, // 1秒过期
            'prefix' => 'test',
            'data_compress' => false,
            'gc_probability' => 0,
            'gc_divisor' => 100,
        ];

        $shortExpireHandler = new FileHandler($this->container, $config);

        $sessionId = 'short_expire_session_id';
        $sessionData = 'short_expire_data';

        // 写入会话数据
        $result = $shortExpireHandler->write($sessionId, $sessionData);
        $this->assertTrue($result);

        // 读取应该成功
        $readData = $shortExpireHandler->read($sessionId);
        $this->assertEquals($sessionData, $readData);

        // 等待超过过期时间
        sleep(2);

        // 再次读取应该返回空
        $readDataAfterExpire = $shortExpireHandler->read($sessionId);
        $this->assertEquals('', $readDataAfterExpire);
    }

    public function testClose(): void
    {
        $this->assertTrue($this->handler->close());
    }

    public function testGetFileName(): void
    {
        $reflection = new ReflectionClass($this->handler);
        $getFileNameMethod = $reflection->getMethod('getFileName');
        $getFileNameMethod->setAccessible(true);

        $filename = $getFileNameMethod->invoke($this->handler, 'test_id');
        $expected = $this->tempDir . '/test/sess_test_id';

        $this->assertEquals($expected, $filename);
    }

    public function testGetFileNameWithAutoCreate(): void
    {
        $reflection = new ReflectionClass($this->handler);
        $getFileNameMethod = $reflection->getMethod('getFileName');
        $getFileNameMethod->setAccessible(true);

        $filename = $getFileNameMethod->invoke($this->handler, 'test_id', true);
        $expected = $this->tempDir . '/test/sess_test_id';

        $this->assertEquals($expected, $filename);

        // 检查目录是否被创建
        $this->assertDirectoryExists(dirname($filename));
    }

    public function testFindFiles(): void
    {
        // 创建一些测试文件
        $testFile1 = $this->tempDir . '/test/sess_find_test_1';
        $testFile2 = $this->tempDir . '/test/sess_find_test_2';

        mkdir(dirname($testFile1), 0755, true);
        file_put_contents($testFile1, 'content1');
        file_put_contents($testFile2, 'content2');

        $reflection = new ReflectionClass($this->handler);
        $findFilesMethod = $reflection->getMethod('findFiles');
        $findFilesMethod->setAccessible(true);

        $filter = function ($item) {
            return strpos($item->getFilename(), 'find_test') !== false;
        };

        $files = iterator_to_array($findFilesMethod->invoke($this->handler, $this->tempDir, $filter));

        $this->assertNotEmpty($files);
        $foundFiles = [];
        foreach ($files as $file) {
            $foundFiles[] = $file->getPathname();
        }

        $this->assertContains($testFile1, $foundFiles);
        $this->assertContains($testFile2, $foundFiles);
    }

    public function testReadNonExistentFile(): void
    {
        $result = $this->handler->read('non_existent_session_id');
        $this->assertEquals('', $result);
    }

    public function testDestroyNonExistentFile(): void
    {
        $result = $this->handler->destroy('non_existent_session_id');
        $this->assertTrue($result); // 删除不存在的文件也应该返回true
    }

    public function testFileLocking(): void
    {
        $sessionId = 'test_lock_session_id';
        $sessionData = 'test_data_with_locking';

        $result = $this->handler->write($sessionId, $sessionData);
        $this->assertTrue($result);

        $readData = $this->handler->read($sessionId);
        $this->assertEquals($sessionData, $readData);
    }
}
