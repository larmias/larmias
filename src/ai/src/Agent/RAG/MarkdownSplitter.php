<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use function array_pop;
use function count;
use function explode;
use function implode;
use function intdiv;
use function max;
use function mb_strlen;
use function mb_substr;
use function min;
use function preg_match;
use function preg_quote;
use function preg_replace;
use function preg_split;
use function str_replace;
use function strlen;
use function substr;
use function trim;

/**
 * Markdown 切块：先按标题分节，再对超长小节按标点切断，重叠保留上下文。
 *
 * 每块带上所属标题，检索时即使块被单独取出也知道自己在讲什么。
 */
class MarkdownSplitter
{
    /**
     * @param int $chunkSize 单块最大字符数
     * @param int $overlap 相邻块重叠字符数
     */
    public function __construct(protected int $chunkSize = 600, protected int $overlap = 100)
    {
        $this->chunkSize = max(100, $chunkSize);
        $this->overlap = max(0, min($this->overlap, intdiv($this->chunkSize, 2)));
    }

    /**
     * @return array<int, array{title: string, content: string}>
     */
    public function split(string $content): array
    {
        $content = $this->trimBlankLines(str_replace(["\r\n", "\r"], "\n", $content));

        if (trim($content) === '') {
            return [];
        }

        $chunks = [];

        foreach ($this->sections($content) as $section) {
            foreach ($this->chunkText($section['content']) as $text) {
                $body = $section['title'] !== '' && ! $this->hasHeading($text)
                    ? $section['title'] . "\n\n" . $text
                    : $text;

                $chunks[] = ['title' => $section['title'], 'content' => $this->trimBlankLines($body)];
            }
        }

        return $chunks;
    }

    /**
     * 按标题层级切分成小节
     * @return array<int, array{title: string, content: string}>
     */
    protected function sections(string $content): array
    {
        $headings = $this->headings($content);

        if ($headings === []) {
            return [['title' => '', 'content' => $content]];
        }

        // 偏移都是字节位置，下面的切片必须同样按字节进行，否则多字节文本会错位
        $sections = [];
        $firstOffset = $headings[0]['offset'];

        // 第一个标题之前的内容作为无标题小节
        if ($firstOffset > 0) {
            $intro = $this->trimBlankLines(substr($content, 0, $firstOffset));

            if (trim($intro) !== '') {
                $sections[] = ['title' => '', 'content' => $intro];
            }
        }

        $count = count($headings);

        for ($i = 0; $i < $count; ++$i) {
            $heading = $headings[$i];
            $start = $heading['offset'];
            $end = $i + 1 < $count ? $headings[$i + 1]['offset'] : strlen($content);
            $length = strlen($heading['line']);
            $body = $this->trimBlankLines(substr($content, $start + $length, $end - $start - $length));

            $sections[] = ['title' => $heading['title'], 'content' => $body];
        }

        return $sections;
    }

    /**
     * 只去掉首尾空行，保留行首缩进（缩进代码块依赖它，也避免缩进的 # 被当成标题）.
     */
    protected function trimBlankLines(string $content): string
    {
        $content = preg_replace('/\A(?:[ \t]*\n)+/', '', $content) ?? $content;

        return preg_replace('/(?:\n[ \t]*)+\z/', '', $content) ?? $content;
    }

    /**
     * 逐行扫描标题，跳过围栏代码块里的 # 行.
     *
     * @return array<int, array{offset: int, line: string, title: string}>
     */
    protected function headings(string $content): array
    {
        $headings = [];
        $offset = 0;
        $fence = null;

        foreach (explode("\n", $content) as $line) {
            $length = strlen($line);

            if ($fence !== null) {
                if (preg_match('/^[ \t]*' . preg_quote($fence['char'], '/') . '{' . $fence['length'] . ',}[ \t]*$/', $line) === 1) {
                    $fence = null;
                }
            } elseif (preg_match('/^[ \t]*(`{3,}|~{3,})/', $line, $match) === 1) {
                $fence = ['char' => $match[1][0], 'length' => strlen($match[1])];
            } elseif (preg_match('/^(#{1,6})[ \t]+(.+)$/', $line, $match) === 1) {
                $headings[] = ['offset' => $offset, 'line' => $line, 'title' => trim($match[2])];
            }

            $offset += $length + 1;
        }

        return $headings;
    }

    /**
     * @return array<int, string>
     */
    protected function chunkText(string $text): array
    {
        $text = $this->trimBlankLines($text);

        if (trim($text) === '') {
            return [];
        }

        $length = mb_strlen($text);

        if ($length <= $this->chunkSize) {
            return [$text];
        }

        $chunks = [];
        $offset = 0;

        while ($offset < $length) {
            $piece = mb_substr($text, $offset, $this->chunkSize);
            $consumed = mb_strlen($piece);

            if ($offset + $consumed < $length) {
                $cut = $this->findBreak($piece);

                if ($cut > 0 && $cut > intdiv($this->chunkSize, 3)) {
                    $piece = mb_substr($piece, 0, $cut);
                    $consumed = $cut;
                }
            }

            $piece = $this->trimBlankLines($piece);

            if (trim($piece) !== '') {
                $chunks[] = $piece;
            }

            if ($offset + $consumed >= $length) {
                break;
            }

            $offset += max(1, $consumed - $this->overlap);
        }

        return $chunks;
    }

    /**
     * 在块尾寻找可读的断点.
     */
    protected function findBreak(string $piece): int
    {
        $window = mb_substr($piece, intdiv(mb_strlen($piece), 2));
        $candidates = preg_split('/(?<=[。！？；!?;\n])/u', $window, -1) ?: [];

        if (count($candidates) <= 1) {
            return 0;
        }

        array_pop($candidates);

        return mb_strlen($piece) - mb_strlen($window) + mb_strlen(implode('', $candidates));
    }

    protected function hasHeading(string $text): bool
    {
        return preg_match('/^#{1,6}\s+/', $text) === 1;
    }
}
