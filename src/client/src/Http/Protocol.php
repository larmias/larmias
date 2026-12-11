<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use Larmias\Contracts\ProtocolInterface;
use Larmias\Http\Message\Stream;
use RuntimeException;
use function array_keys;
use function array_reverse;
use function explode;
use function fwrite;
use function inflate_add;
use function inflate_init;
use function is_resource;
use function is_string;
use function strlen;
use function strtolower;
use function trim;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_ENCODING_RAW;
use const ZLIB_FINISH;
use const ZLIB_SYNC_FLUSH;

class Protocol implements ProtocolInterface
{
    private StreamParser $parser;
    private ?Response $response = null;
    private int $received = 0;

    /**
     * sink 模式的增量解压器链（按解码顺序）
     * @var array<int, array{context: \InflateContext, encoding: string, resolved: bool, probe: string}>|null
     */
    private ?array $inflaters = null;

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
                $this->initSinkInflaters($event);
            } elseif ($this->sinkDecoded) {
                // 边收边解压边落盘，避免大文件在内存里堆一份完整内容
                $this->writeSink($event);
            } elseif (is_resource($this->sink)) {
                fwrite($this->sink, $event);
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

        // 多层编码按声明的逆序逐层解码
        $decoded = $body;
        foreach (array_reverse(explode(',', $encoding)) as $item) {
            $item = trim($item);
            if ($item === '' || $item === 'identity') {
                continue;
            }
            $decoded = $this->inflate($decoded, $item);
        }

        return $response->withBody(Stream::create($decoded))
            ->withoutHeader('Content-Encoding')
            ->withoutHeader('Transfer-Encoding')
            ->withHeader('Content-Length', (string)strlen($decoded));
    }

    private function inflate(string $body, string $encoding): string
    {
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('ext-zlib is required to decode ' . $encoding);
        }

        if ($encoding === 'gzip' || $encoding === 'x-gzip') {
            $decoded = @gzdecode($body);
        } elseif ($encoding === 'deflate') {
            // deflate 有 zlib 包装与裸流两种写法
            $decoded = @gzuncompress($body);
            if ($decoded === false) {
                $decoded = @gzinflate($body);
            }
        } else {
            throw new RuntimeException('Unsupported Content-Encoding: ' . $encoding);
        }

        if ($decoded === false) {
            throw new RuntimeException('Failed to decode ' . $encoding . ' response body');
        }

        return $decoded;
    }

    /**
     * 建立 sink 模式的增量解压器链；不认识的编码直接报错，避免静默落一份压缩数据
     */
    private function initSinkInflaters(Response $response): void
    {
        if (!is_resource($this->sink)) {
            return;
        }

        $encodings = [];
        foreach (explode(',', strtolower($response->getHeaderLine('Content-Encoding'))) as $item) {
            $item = trim($item);
            if ($item !== '' && $item !== 'identity') {
                $encodings[] = $item;
            }
        }

        if ($encodings === []) {
            return;
        }

        $inflaters = [];
        foreach (array_reverse($encodings) as $item) {
            $inflaters[] = [
                'context' => $this->createInflater($item),
                'encoding' => $item,
                // deflate 有 zlib 包装与裸流两种写法，要等攒够 2 字节才能判定
                'resolved' => $item !== 'deflate',
                'probe' => '',
            ];
        }

        $this->inflaters = $inflaters;
        $this->sinkDecoded = true;
    }

    private function createInflater(string $encoding): \InflateContext
    {
        if (!extension_loaded('zlib')) {
            throw new RuntimeException('ext-zlib is required to decode ' . $encoding);
        }

        if ($encoding === 'gzip' || $encoding === 'x-gzip') {
            $mode = ZLIB_ENCODING_GZIP;
        } elseif ($encoding === 'deflate') {
            $mode = ZLIB_ENCODING_DEFLATE;
        } else {
            throw new RuntimeException('Unsupported Content-Encoding: ' . $encoding);
        }

        $context = inflate_init($mode);
        if ($context === false) {
            throw new RuntimeException('Failed to initialize ' . $encoding . ' decoder');
        }

        return $context;
    }

    private function writeSink(string $data): void
    {
        if ($this->inflaters === null || !is_resource($this->sink)) {
            return;
        }

        $chunk = $data;
        foreach (array_keys($this->inflaters) as $index) {
            $chunk = $this->inflateSinkChunk($index, $chunk, ZLIB_SYNC_FLUSH);
        }

        if ($chunk !== '') {
            fwrite($this->sink, $chunk);
        }
    }

    /**
     * 收尾：让解压器吐出最后一段数据
     */
    private function finishSink(): void
    {
        if ($this->inflaters === null) {
            return;
        }

        $chunk = '';
        foreach (array_keys($this->inflaters) as $index) {
            // 数据流不完整时返回 false，完整性交给 StreamParser 的截断检查，不在这里误报
            $decoded = @inflate_add($this->inflaters[$index]['context'], $chunk, ZLIB_FINISH);
            $chunk = is_string($decoded) ? $decoded : '';
        }

        if ($chunk !== '' && is_resource($this->sink)) {
            fwrite($this->sink, $chunk);
        }

        $this->inflaters = null;
    }

    private function inflateSinkChunk(int $index, string $data, int $flush): string
    {
        $inflater = $this->inflaters[$index];

        if (!$inflater['resolved']) {
            return $this->resolveDeflateInflater($index, $data, $flush);
        }

        $decoded = @inflate_add($inflater['context'], $data, $flush);
        if ($decoded === false) {
            throw new RuntimeException('Failed to decode response body while writing to sink');
        }

        return $decoded;
    }

    /**
     * deflate 需要攒够 2 字节才能区分 zlib 包装与裸流，zlib 上下文失败时降级重建
     */
    private function resolveDeflateInflater(int $index, string $data, int $flush): string
    {
        $this->inflaters[$index]['probe'] .= $data;
        $probe = $this->inflaters[$index]['probe'];
        if (strlen($probe) < 2) {
            return '';
        }

        $decoded = @inflate_add($this->inflaters[$index]['context'], $probe, $flush);
        if ($decoded === false) {
            $raw = inflate_init(ZLIB_ENCODING_RAW);
            if ($raw !== false) {
                $decoded = @inflate_add($raw, $probe, $flush);
                if ($decoded !== false) {
                    $this->inflaters[$index]['context'] = $raw;
                }
            }
        }

        $this->inflaters[$index]['resolved'] = true;
        $this->inflaters[$index]['probe'] = '';

        if ($decoded === false) {
            throw new RuntimeException('Failed to decode response body while writing to sink');
        }

        return $decoded;
    }
}
