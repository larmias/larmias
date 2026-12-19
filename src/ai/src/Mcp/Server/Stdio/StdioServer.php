<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Stdio;

use JsonException;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;

use function feof;
use function fflush;
use function fgets;
use function fwrite;
use function is_array;
use function json_decode;
use function json_encode;
use function str_ends_with;
use function trim;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 逐行 JSON-RPC 的 stdio 传输。
 *
 * 协议输出只能写 STDOUT，日志必须写 STDERR，避免污染客户端解析。
 */
class StdioServer
{
    public function __construct(
        protected McpProtocol $protocol,
        protected int $maxLineLength = 1048576,
    ) {
    }

    /**
     * @param null|resource $input
     * @param null|resource $output
     */
    public function serve(mixed $input = null, mixed $output = null): void
    {
        $input ??= STDIN;
        $output ??= STDOUT;

        // stdio 没有会话头：initialize 签发的会话在这条连接内复用，
        // 否则开启会话校验（session.driver 为 memory/cache）后 initialize 之后的请求都会被拒绝
        $sessionId = null;

        try {
            while (($line = fgets($input, $this->maxLineLength + 1)) !== false) {
                // 只读到上限长度：超长行不会整行进内存，剩下的部分直接丢弃
                if (! str_ends_with($line, "\n") && ! feof($input)) {
                    $this->drain($input);
                    $this->write($output, $this->error(null, ErrorCode::INVALID_REQUEST, 'Request line is too long.'));

                    continue;
                }

                $line = trim($line);

                if ($line === '') {
                    continue;
                }

                try {
                    $message = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException) {
                    $this->write($output, $this->error(null, ErrorCode::PARSE_ERROR, 'Invalid JSON payload.'));
                    continue;
                }

                if (! is_array($message)) {
                    $this->write($output, $this->error(null, ErrorCode::INVALID_REQUEST, 'Request must be a JSON object.'));
                    continue;
                }

                $result = $this->protocol->handle($message, $sessionId);

                if ($result['session'] !== null) {
                    $sessionId = $result['session']->id;
                }

                if ($result['payload'] !== null) {
                    $this->write($output, $result['payload']);
                }
            }
        } finally {
            $this->protocol->endSession($sessionId);
        }
    }

    /**
     * 丢弃超长行的剩余内容.
     *
     * @param resource $input
     */
    protected function drain(mixed $input): void
    {
        while (($chunk = fgets($input, 8192)) !== false && ! str_ends_with($chunk, "\n")) {
            // 继续丢弃
        }
    }

    /**
     * @param resource $output
     * @param array<string, mixed> $payload
     */
    protected function write(mixed $output, array $payload): void
    {
        fwrite($output, json_encode(
            $payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n");
        fflush($output);
    }

    /**
     * @return array<string, mixed>
     */
    protected function error(mixed $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
