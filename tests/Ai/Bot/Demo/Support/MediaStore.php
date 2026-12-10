<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Demo\Support;

use RuntimeException;

use function basename;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function mb_substr;
use function microtime;
use function mkdir;
use function pathinfo;
use function preg_replace;
use function random_bytes;
use function rawurlencode;
use function scandir;
use function str_replace;
use function strlen;
use function substr;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;

/**
 * 收到的媒体文件落盘与读取。
 *
 * 目录结构：media/{id}/{原始文件名}，同目录下 meta.json 记录原始名与大小。
 * 保留原始文件名便于直接查看；按 id 分目录避免重名覆盖，HTTP 进程也能按 id 定位。
 */
final class MediaStore
{
    /** 单个文件上限，避免整块读进内存时把进程撑爆 */
    private const MAX_BYTES = 20 * 1024 * 1024;

    private const META = 'meta.json';

    public function __construct(private readonly string $directory)
    {
    }

    /**
     * @return array{id: string, name: string, size: int, url: string, time: float}
     */
    public function save(string $id, string $content, string $filename): array
    {
        if ($content === '') {
            throw new RuntimeException('下载内容为空。');
        }

        if (strlen($content) > self::MAX_BYTES) {
            throw new RuntimeException('文件超过 20MB，已跳过保存。');
        }

        $id = $this->normalizeId($id);
        $name = $this->normalizeName($filename);

        $dir = $this->directory . '/' . $id;

        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $name = $this->uniqueName($dir, $name);
        $path = $dir . '/' . $name;

        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('写入文件失败：' . $path);
        }

        $meta = [
            'id' => $id,
            'name' => $name,
            'size' => strlen($content),
            'time' => microtime(true),
        ];

        file_put_contents(
            $dir . '/' . self::META,
            (string) json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $meta + ['url' => '/media?id=' . rawurlencode($id)];
    }

    /**
     * @return null|array{path: string, name: string, size: int}
     */
    public function find(string $id): ?array
    {
        $id = $this->normalizeId($id, false);

        if ($id === '') {
            return null;
        }

        $dir = $this->directory . '/' . $id;

        if (! is_dir($dir)) {
            return null;
        }

        $path = '';
        $name = '';

        // 优先读 meta.json：文件系统对非 ASCII 名的处理差异不会影响下载名
        $meta = json_decode((string) @file_get_contents($dir . '/' . self::META), true);

        if (is_array($meta) && is_string($meta['name'] ?? null) && $meta['name'] !== '') {
            $name = $meta['name'];
            $path = $dir . '/' . $name;
        }

        if ($path === '' || ! is_file($path)) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === self::META) {
                    continue;
                }

                $path = $dir . '/' . $entry;
                $name = $entry;
                break;
            }
        }

        if (! is_file($path)) {
            return null;
        }

        return [
            'path' => $path,
            'name' => $name !== '' ? $name : basename($path),
            'size' => (int) filesize($path),
        ];
    }

    /**
     * 只保留字母数字与 _ -，避免拼出路径穿越。
     */
    private function normalizeId(string $id, bool $fallback = true): string
    {
        $id = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $id);

        if ($id === '') {
            return $fallback ? 'media-' . bin2hex(random_bytes(8)) : '';
        }

        return substr($id, 0, 64);
    }

    /**
     * 只去掉路径分隔符、Windows 非法字符和控制字符，其余原样保留（中文、空格、括号等）。
     */
    private function normalizeName(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]/u', '', $name);
        $name = trim($name, " .\t");

        if ($name === '' || $name === '.' || $name === '..') {
            return 'file';
        }

        if (mb_strlen($name) > 120) {
            $extension = pathinfo($name, PATHINFO_EXTENSION);
            $base = pathinfo($name, PATHINFO_FILENAME);
            $name = mb_substr($base, 0, 100) . ($extension !== '' ? '.' . $extension : '');
        }

        return $name;
    }

    /**
     * 同名文件不覆盖，追加 (1)(2)。
     */
    private function uniqueName(string $dir, string $name): string
    {
        if (! is_file($dir . '/' . $name)) {
            return $name;
        }

        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $base = pathinfo($name, PATHINFO_FILENAME);
        $suffix = $extension !== '' ? '.' . $extension : '';

        for ($i = 1; $i < 100; $i++) {
            $candidate = $base . '(' . $i . ')' . $suffix;

            if (! is_file($dir . '/' . $candidate)) {
                return $candidate;
            }
        }

        return bin2hex(random_bytes(4)) . $suffix;
    }
}
