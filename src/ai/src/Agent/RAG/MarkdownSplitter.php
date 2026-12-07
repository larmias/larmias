<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\RAG;

use function mb_strlen;
use function mb_substr;
use function preg_match;
use function preg_match_all;
use function preg_split;
use function str_replace;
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
        $content = trim(str_replace(["\r\n", "\r"], "\n", $content));

        if ($content === '') {
            return [];
        }

        $chunks = [];

        foreach ($this->sections($content) as $section) {
            foreach ($this->chunkText($section['content']) as $text) {
                $body = $section['title'] !== '' && ! $this->hasHeading($text)
                    ? $section['title'] . "\n\n" . $text
                    : $text;

                $chunks[] = ['title' => $section['title'], 'content' => trim($body)];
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
        $sections = [];

        if (preg_match_all('/^(#{1,6})\s+(.+)$/m', $content, $matches, PREG_OFFSET_CAPTURE) === 0) {
            return [['title' => '', 'content' => $content]];
        }

        // 第一个标题之前的内容作为无标题小节
        $firstOffset = $matches[0][0][1];

        if ($firstOffset > 0) {
            $intro = trim(mb_substr($content, 0, $firstOffset));

            if ($intro !== '') {
                $sections[] = ['title' => '', 'content' => $intro];
            }
        }

        $count = count($matches[0]);

        for ($i = 0; $i < $count; ++$i) {
            $title = trim($matches[2][$i][0]);
            $start = $matches[0][$i][1];
            $end = $i + 1 < $count ? $matches[0][$i + 1][1] : mb_strlen($content);
            $body = trim(mb_substr($content, $start + mb_strlen($matches[0][$i][0]), $end - $start - mb_strlen($matches[0][$i][0])));

            $sections[] = ['title' => $title, 'content' => $body];
        }

        return $sections;
    }

    /**
     * @return array<int, string>
     */
    protected function chunkText(string $text): array
    {
        $text = trim($text);

        if ($text === '') {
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

            $piece = trim($piece);

            if ($piece !== '') {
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
