<?php

declare(strict_types=1);

namespace Larmias\Testing\Traits;

use Larmias\Testing\Engine;
use RuntimeException;
use Throwable;

/**
 * 为测试类提供本地 TCP/HTTP 服务的启动、等待与清理能力。
 *
 * 用法：
 *   protected static ?string $testServerScript = __DIR__ . '/http_test_server.php';
 *   public static function setUpBeforeClass(): void { static::startTestServer(); }
 *   public static function tearDownAfterClass(): void { static::stopAllTestServers(); }
 */
trait StartsLocalServer
{
    /**
     * @var array<int, resource>
     */
    protected static array $testServers = [];

    /**
     * @var array<int, string>
     */
    protected static array $testServerLogs = [];

    protected static ?int $testServerPort = null;

    protected static bool $testServersDisabled = false;

    /**
     * 引擎模式下不启动子进程服务：Swoole 要求 proc_open 在协程内调用，
     * 而 PHPUnit 的类级钩子可能运行在非协程上下文，会直接抛 Swoole\Error。
     */
    protected static function disableTestServersInEngine(): bool
    {
        if (!function_exists('proc_open')) {
            static::$testServersDisabled = true;
            return true;
        }

        $engine = Engine::name();
        if ($engine !== null && $engine !== 'none') {
            static::$testServersDisabled = true;
            return true;
        }

        return false;
    }

    /**
     * 若服务被禁用则跳过当前测试
     */
    protected function skipIfTestServersDisabled(): void
    {
        if (static::$testServersDisabled) {
            $this->markTestSkipped('Local server tests run with --engine=none (proc_open is unavailable in the Swoole engine context).');
        }
    }

    /**
     * 启动一个本地测试服务，返回监听端口
     */
    protected static function startTestServer(?string $script = null, ?int $port = null, array $args = []): int
    {
        $script ??= static::$testServerScript ?? null;
        if ($script === null || !is_file($script)) {
            throw new RuntimeException('Test server script not found: ' . (string)$script);
        }

        $port ??= random_int(20000, 40000);
        if (isset(static::$testServers[$port])) {
            throw new RuntimeException(sprintf('Test server on port %d is already running.', $port));
        }

        // 使用数组形式绕过 shell，兼容 swoole-cli 下 PHP_BINARY 不可直接调用的场景
        $command = array_merge([static::testPhpBinary(), $script, (string)$port], $args);
        $logFile = static::testServerLogFile($port);

        // 输出重定向到文件而不是管道：管道无人读取时子进程会写阻塞导致测试挂死
        try {
            $process = @proc_open($command, [
                0 => ['pipe', 'r'],
                1 => ['file', $logFile, 'a'],
                2 => ['file', $logFile, 'a'],
            ], $pipes);
        } catch (Throwable $e) {
            // 非协程上下文调用 proc_open 时 Swoole 会抛 Swoole\Error
            static::$testServersDisabled = true;
            throw new RuntimeException('Unable to start local server: ' . $e->getMessage(), 0, $e);
        }

        if (!is_resource($process)) {
            throw new RuntimeException('Failed to start test server.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        static::$testServers[$port] = $process;
        static::$testServerLogs[$port] = $logFile;
        static::$testServerPort = $port;

        try {
            static::waitForServerPort($port);
        } catch (Throwable $e) {
            static::stopTestServer($port);
            throw $e;
        }

        return $port;
    }

    /**
     * 停止指定端口的测试服务；未指定则停止最后一个
     */
    protected static function stopTestServer(?int $port = null): void
    {
        $port ??= static::$testServerPort;
        if ($port === null || !isset(static::$testServers[$port])) {
            return;
        }

        $process = static::$testServers[$port];
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }

        unset(static::$testServers[$port]);

        if (isset(static::$testServerLogs[$port])) {
            @unlink(static::$testServerLogs[$port]);
            unset(static::$testServerLogs[$port]);
        }

        if (static::$testServerPort === $port) {
            static::$testServerPort = null;
        }
    }

    /**
     * 停止当前测试类启动的所有服务
     */
    protected static function stopAllTestServers(): void
    {
        foreach (array_keys(static::$testServers) as $port) {
            static::stopTestServer((int)$port);
        }
    }

    /**
     * 等待端口可连接
     */
    protected static function waitForServerPort(int $port, int $timeoutMs = 5000): void
    {
        $deadline = microtime(true) + $timeoutMs / 1000;
        do {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $log = static::readServerLog($port);
        throw new RuntimeException(sprintf(
            'Test server on port %d failed to start: %s%s',
            $port,
            (string)($errstr ?? 'unknown error'),
            $log === '' ? '' : PHP_EOL . $log
        ));
    }

    /**
     * 服务日志文件路径
     */
    protected static function testServerLogFile(int $port): string
    {
        return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'larmias-test-server-' . $port . '.log';
    }

    /**
     * 读取服务日志尾部用于报错
     */
    protected static function readServerLog(?int $port = null): string
    {
        $port ??= static::$testServerPort;
        if ($port === null) {
            return '';
        }

        $file = static::$testServerLogs[$port] ?? static::testServerLogFile($port);
        if (!is_file($file)) {
            return '';
        }

        $content = (string)@file_get_contents($file);
        return $content === '' ? '' : trim(substr($content, -2000));
    }

    /**
     * 服务 URL
     */
    protected static function serverUrl(string $path = '', ?int $port = null): string
    {
        $port ??= static::$testServerPort;
        if ($port === null) {
            throw new RuntimeException('No test server is running.');
        }
        return 'http://127.0.0.1:' . $port . $path;
    }

    /**
     * 获取当前测试服务端口
     */
    protected static function serverPort(): int
    {
        if (static::$testServerPort === null) {
            throw new RuntimeException('No test server is running.');
        }
        return static::$testServerPort;
    }

    /**
     * swoole-cli 的 PHP_BINARY 不可直接用于 shell，允许显式指定
     */
    private static function testPhpBinary(): string
    {
        $php = getenv('LARMIAS_TEST_PHP') ?: getenv('TEST_PHP_BINARY');
        if (is_string($php) && $php !== '') {
            return $php;
        }
        if (PHP_BINARY !== '' && is_executable(PHP_BINARY)) {
            return PHP_BINARY;
        }
        return 'php';
    }
}
