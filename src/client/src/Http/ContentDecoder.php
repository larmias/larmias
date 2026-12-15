<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use InflateContext;
use RuntimeException;

use function array_keys;
use function array_reverse;
use function explode;
use function extension_loaded;
use function inflate_add;
use function inflate_get_read_len;
use function inflate_get_status;
use function inflate_init;
use function strlen;
use function strtolower;
use function substr;
use function trim;

use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_ENCODING_RAW;
use const ZLIB_STREAM_END;
use const ZLIB_SYNC_FLUSH;

/**
 * 支持多层编码与多成员 gzip 的增量解压器，普通响应与 sink 写入共用。
 */
final class ContentDecoder
{
    /**
     * @var array<int, array{encoding: string, mode: int, multi: bool, context: null|InflateContext, resolved: bool, probe: string, fed: int, started: bool, ended: bool}>
     */
    private array $layers = [];

    private int $received = 0;

    private bool $finished = false;

    public function __construct(string $encodingHeader)
    {
        $encodings = [];
        foreach (explode(',', strtolower($encodingHeader)) as $item) {
            $item = trim($item);
            if ($item !== '' && $item !== 'identity') {
                $encodings[] = $item;
            }
        }

        if ($encodings === []) {
            return;
        }

        if (! extension_loaded('zlib')) {
            throw new RuntimeException('ext-zlib is required to decode ' . $encodings[0]);
        }

        // 多层编码按声明的逆序逐层解码
        foreach (array_reverse($encodings) as $item) {
            if ($item === 'gzip' || $item === 'x-gzip') {
                $this->layers[] = $this->createLayer($item, ZLIB_ENCODING_GZIP, true);
            } elseif ($item === 'deflate') {
                $this->layers[] = $this->createLayer($item, ZLIB_ENCODING_DEFLATE, false);
            } else {
                throw new RuntimeException('Unsupported Content-Encoding: ' . $item);
            }
        }
    }

    public function isEmpty(): bool
    {
        return $this->layers === [];
    }

    /**
     * 喂入一段压缩数据，返回本次可解出的明文.
     */
    public function push(string $data): string
    {
        if ($this->layers === []) {
            return $data;
        }
        if ($data === '') {
            return '';
        }

        $this->received += strlen($data);
        $chunk = $data;
        foreach (array_keys($this->layers) as $index) {
            $chunk = $this->decodeLayer($index, $chunk);
            if ($chunk === '') {
                break;
            }
        }

        return $chunk;
    }

    /**
     * 结束解码：校验整个压缩流正常结束，截断或缺少成员时抛异常.
     */
    public function finish(): string
    {
        if ($this->finished || $this->layers === [] || $this->received === 0) {
            $this->finished = true;
            return '';
        }

        foreach ($this->layers as $layer) {
            if ($layer['probe'] !== '' || ! $layer['started'] || ! $layer['ended']) {
                throw new RuntimeException('Failed to decode ' . $layer['encoding'] . ' response body: truncated stream');
            }
        }

        $this->finished = true;
        return '';
    }

    /**
     * @return array{encoding: string, mode: int, multi: bool, context: null|InflateContext, resolved: bool, probe: string, fed: int, started: bool, ended: bool}
     */
    private function createLayer(string $encoding, int $mode, bool $multi): array
    {
        return [
            'encoding' => $encoding,
            'mode' => $mode,
            'multi' => $multi,
            'context' => null,
            'resolved' => $encoding !== 'deflate',
            'probe' => '',
            'fed' => 0,
            'started' => false,
            'ended' => false,
        ];
    }

    private function decodeLayer(int $index, string $data): string
    {
        if ($data === '') {
            return '';
        }

        $layer = &$this->layers[$index];
        if (! $layer['resolved']) {
            // deflate 有 zlib 包装与裸流两种写法，要攒够 2 字节才能判定
            $layer['probe'] .= $data;
            if (strlen($layer['probe']) < 2) {
                return '';
            }
            $probe = $layer['probe'];
            $layer['probe'] = '';
            $layer['resolved'] = true;

            $context = $this->createContext(ZLIB_ENCODING_DEFLATE, $layer['encoding']);
            $decoded = @inflate_add($context, $probe, ZLIB_SYNC_FLUSH);
            if ($decoded === false) {
                $context = $this->createContext(ZLIB_ENCODING_RAW, $layer['encoding']);
                $decoded = @inflate_add($context, $probe, ZLIB_SYNC_FLUSH);
            }
            if ($decoded === false) {
                throw new RuntimeException('Failed to decode ' . $layer['encoding'] . ' response body');
            }

            $layer['context'] = $context;
            $layer['started'] = true;
            $layer['ended'] = false;
            $layer['fed'] = strlen($probe);

            $output = $decoded;
            if (inflate_get_status($context) === ZLIB_STREAM_END) {
                $consumed = inflate_get_read_len($context);
                $layer['ended'] = true;
                $layer['fed'] = 0;
                $rest = substr($probe, $consumed);
                if ($rest !== '') {
                    $output .= $this->feedResolved($index, $rest);
                }
            }

            return $output;
        }

        return $this->feedResolved($index, $data);
    }

    private function feedResolved(int $index, string $data): string
    {
        $output = '';
        $chunk = $data;
        while ($chunk !== '') {
            $layer = &$this->layers[$index];
            if ($layer['ended']) {
                if (! $layer['multi']) {
                    throw new RuntimeException('Failed to decode ' . $layer['encoding'] . ' response body: trailing data');
                }
                // gzip 允许拼接多个成员，上一个成员结束后新建解压器消费后续成员
                $layer['context'] = $this->createContext($layer['mode'], $layer['encoding']);
                $layer['ended'] = false;
                $layer['fed'] = 0;
            }
            if ($layer['context'] === null) {
                $layer['context'] = $this->createContext($layer['mode'], $layer['encoding']);
                $layer['ended'] = false;
                $layer['fed'] = 0;
            }

            $context = $layer['context'];
            $fedBefore = $layer['fed'];
            $decoded = @inflate_add($context, $chunk, ZLIB_SYNC_FLUSH);
            if ($decoded === false) {
                throw new RuntimeException('Failed to decode ' . $layer['encoding'] . ' response body');
            }

            $output .= $decoded;
            $layer['started'] = true;
            $layer['fed'] = $fedBefore + strlen($chunk);

            if (inflate_get_status($context) !== ZLIB_STREAM_END) {
                break;
            }

            $consumed = inflate_get_read_len($context) - $fedBefore;
            if ($consumed < 0 || $consumed > strlen($chunk)) {
                $consumed = strlen($chunk);
            }
            $rest = substr($chunk, $consumed);
            $layer['ended'] = true;
            $layer['fed'] = 0;
            $chunk = $rest;
            unset($layer);
        }
        unset($layer);

        return $output;
    }

    private function createContext(int $mode, string $encoding): InflateContext
    {
        $context = inflate_init($mode);
        if ($context === false) {
            throw new RuntimeException('Failed to initialize ' . $encoding . ' decoder');
        }

        return $context;
    }
}
