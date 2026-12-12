<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Workflow;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Workerman\Worker;

use function array_keys;
use function array_reverse;
use function class_exists;
use function explode;
use function extension_loaded;
use function fclose;
use function json_decode;
use function proc_close;
use function proc_open;
use function rtrim;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function trim;

use const JSON_THROW_ON_ERROR;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class EngineParallelTest extends TestCase
{
    protected const MARKER = 'PROBE_RESULT: ';

    public function testSwooleBranchesRunConcurrently(): void
    {
        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('The swoole extension is not available.');
        }

        $result = $this->probe('swoole');

        $this->assertTrue($result['overlap'], 'The branches did not overlap in time.');
        $this->assertSame('completed', $result['status']);
        $this->assertSame(['a', 'b'], array_keys($result['branches']));
    }

    public function testWorkermanBranchesRunConcurrently(): void
    {
        if (! class_exists(Worker::class)) {
            $this->markTestSkipped('The workerman package is not available.');
        }

        $result = $this->probe('workerman');

        $this->assertTrue($result['overlap'], 'The branches did not overlap in time.');
        $this->assertSame('completed', $result['status']);
        $this->assertSame(['a', 'b'], array_keys($result['branches']));
    }

    /**
     * @return array<string, mixed>
     */
    protected function probe(string $engine): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/engine_parallel_probe.php', $engine],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (! is_resource($process)) {
            $this->fail('Unable to start the parallel probe.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        foreach (array_reverse(explode("\n", trim($stdout))) as $line) {
            $line = rtrim($line);

            if (! str_starts_with($line, self::MARKER)) {
                continue;
            }

            $payload = json_decode(substr($line, strlen(self::MARKER)), true, flags: JSON_THROW_ON_ERROR);

            $this->assertIsArray($payload);

            // Swoole 在 Windows 上独立进程收尾时可能异常退出，探针结果已经输出，以结果为准。
            if ($engine !== 'swoole') {
                $this->assertSame(0, $exitCode, $stderr . "\n" . $stdout);
            }

            return $payload;
        }

        $this->fail('The parallel probe did not return a result.' . "\n" . $stdout . "\n" . $stderr);
    }
}
