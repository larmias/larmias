<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use Larmias\Contracts\ProtocolInterface;
use Larmias\Http\Message\Stream;
use RuntimeException;
use Throwable;
use function fwrite;
use function is_resource;
use function strlen;
use function substr;

class Protocol implements ProtocolInterface
{
    private StreamParser $parser;
    private ?Response $response = null;
    private int $received = 0;

    /** sink 模式下的增量解压器 */
    private ?ContentDecoder $decoder = null;

    /** sink 模式的响应体是否已按 Content-Encoding 解码 */
    private bool $sinkDecoded = false;

    /**
     * @param bool $head
     * @param resource|null $sink 响应体直接写入该句柄，不再进内存
     */
    public function __construct(private bool $head = false, private mixed $sink = null)
    {
        $this->parser = new StreamParser($head, false);
    }

    /** ProtocolHandler supplies the accumulated bytes until the frame is complete. */
    public function input(mixed $data): int
    {
        $this->push(substr((string)$data, $this->received));
        return $this->parser->isComplete() ? $this->received - $this->parser->remainingBytes() : 0;
    }

    public function push(string $bytes): bool
    {
        $this->received += strlen($bytes);
        foreach ($this->parser->push($bytes) as $event) {
            if ($event instanceof Response) {
                $this->response = $event;
                $this->initSinkDecoder($event);
            } elseif ($this->sinkDecoded) {
                // 边收边解压边落盘，避免大文件在内存里堆一份完整内容
                $this->writeSink($event);
            } elseif (is_resource($this->sink)) {
                $this->writeAll($this->sink, $event);
            } else {
                $this->response->getBody()->write($event);
            }
        }
        return $this->parser->isComplete();
    }

    public function finish(): void
    {
        $this->parser->finish();
    }

    public function pack(mixed $data): string
    {
        return (string)$data;
    }

    public function unpack(string $data): Response
    {
        if (!$this->parser->isComplete() || $this->response === null) {
            throw new RuntimeException('Incomplete HTTP response');
        }
        $this->finishSink();
        $response = $this->decodeBody($this->response);
        $response->getBody()->rewind();
        $this->response = null;
        $this->received = 0;
        $this->sinkDecoded = false;
        $this->decoder = null;
        $this->parser = new StreamParser($this->head, false);
        return $response;
    }

    private function decodeBody(Response $response): Response
    {
        $encoding = strtolower($response->getHeaderLine('Content-Encoding'));
        if ($encoding === '' || $encoding === 'identity') {
            return $response;
        }

        // 响应体已经直接写进 sink：数据在写盘前就已完成解码，这里只清理与实体相关的头
        if (is_resource($this->sink)) {
            if (!$this->sinkDecoded) {
                return $response;
            }

            return $response->withoutHeader('Content-Encoding')
                ->withoutHeader('Transfer-Encoding')
                ->withoutHeader('Content-Length');
        }

        $body = (string)$response->getBody();
        // HEAD、204、304 没有响应体，服务端仍可能带 Content-Encoding，不能当成解码失败
        if ($body === '') {
            return $response->withoutHeader('Content-Encoding')->withoutHeader('Transfer-Encoding');
        }

        $decoder = new ContentDecoder($encoding);
        $decoded = $decoder->push($body) . $decoder->finish();

        return $response->withBody(Stream::create($decoded))
            ->withoutHeader('Content-Encoding')
            ->withoutHeader('Transfer-Encoding')
            ->withHeader('Content-Length', (string)strlen($decoded));
    }

    /**
     * 建立 sink 模式的增量解压器；不认识的编码直接报错，避免静默落一份压缩数据
     */
    private function initSinkDecoder(Response $response): void
    {
        if (!is_resource($this->sink)) {
            return;
        }

        $decoder = new ContentDecoder($response->getHeaderLine('Content-Encoding'));
        if ($decoder->isEmpty()) {
            return;
        }

        $this->decoder = $decoder;
        $this->sinkDecoded = true;
    }

    private function writeSink(string $data): void
    {
        if ($this->decoder === null || !is_resource($this->sink)) {
            return;
        }

        $chunk = $this->decoder->push($data);
        if ($chunk !== '') {
            $this->writeAll($this->sink, $chunk);
        }
    }

    /**
     * 收尾：校验压缩流完整并让解压器吐出最后一段数据
     */
    private function finishSink(): void
    {
        if ($this->decoder === null) {
            return;
        }

        $chunk = $this->decoder->finish();
        if ($chunk !== '' && is_resource($this->sink)) {
            $this->writeAll($this->sink, $chunk);
        }

        $this->decoder = null;
    }

    /**
     * 写完整段数据：处理短写并拒绝写入失败，避免静默丢掉部分响应体
     */
    private function writeAll(mixed $stream, string $data): void
    {
        $length = strlen($data);
        $written = 0;
        while ($written < $length) {
            try {
                $result = @fwrite($stream, $written === 0 ? $data : substr($data, $written));
            } catch (Throwable $e) {
                throw new RuntimeException('Failed to write response body', 0, $e);
            }
            if ($result === false || $result === 0) {
                throw new RuntimeException('Failed to write response body');
            }
            $written += $result;
        }
    }
}
