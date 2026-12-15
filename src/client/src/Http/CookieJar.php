<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use function array_map;
use function array_shift;
use function ctype_digit;
use function explode;
use function implode;
use function ltrim;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcasecmp;
use function strrpos;
use function strtolower;
use function strtotime;
use function substr;
use function time;
use function trim;

/**
 * 实例级内存 Cookie 存储，只处理 name/value/domain/path/expires/max-age/secure
 */
final class CookieJar
{
    /**
     * @var array<string, array{name: string, value: string, domain: string, hostOnly: bool, path: string, expires: int, secure: bool}>
     */
    private array $cookies = [];

    /**
     * @param string[] $setCookieHeaders 响应里的全部 Set-Cookie 头
     */
    public function store(array $setCookieHeaders, string $host, string $path): void
    {
        $host = strtolower($host);

        foreach ($setCookieHeaders as $header) {
            $parts = array_map('trim', explode(';', $header));
            $pair = array_shift($parts);
            if (!str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);
            $name = trim($name);
            if ($name === '') {
                continue;
            }

            $cookie = [
                'name' => $name,
                'value' => trim($value),
                'domain' => $host,
                'hostOnly' => true,
                'path' => $this->defaultPath($path),
                'expires' => 0,
                'secure' => false,
            ];
            $hasMaxAge = false;
            $invalidExpires = false;

            foreach ($parts as $part) {
                if (!str_contains($part, '=')) {
                    if (strcasecmp($part, 'Secure') === 0) {
                        $cookie['secure'] = true;
                    }
                    continue;
                }

                [$key, $val] = explode('=', $part, 2);
                $key = strtolower(trim($key));
                $val = trim($val);

                if ($key === 'domain') {
                    $cookie['domain'] = strtolower(ltrim($val, '.'));
                    // 显式指定 Domain 时即使等于当前主机也按域 Cookie 处理
                    $cookie['hostOnly'] = false;
                } elseif ($key === 'path') {
                    $cookie['path'] = $val === '' ? '/' : $val;
                } elseif ($key === 'max-age') {
                    if (ctype_digit($val) || str_starts_with($val, '-')) {
                        $cookie['expires'] = time() + (int)$val;
                        $hasMaxAge = true;
                    }
                } elseif ($key === 'expires' && !$hasMaxAge) {
                    // RFC 6265：同时存在时 Max-Age 优先，Expires 只能在其缺失或非法时生效
                    $timestamp = strtotime($val);
                    if ($timestamp === false) {
                        $invalidExpires = true;
                    } else {
                        $cookie['expires'] = $timestamp;
                    }
                }
            }

            // Expires 解析不了又没有被 Max-Age 覆盖时，失效时间未知，
            // 落库会变成永不过期的会话 cookie，直接丢弃更安全
            if ($invalidExpires && !$hasMaxAge) {
                continue;
            }

            // 只接受当前主机及其父域，避免被写入无关域的 cookie
            if ($cookie['domain'] !== $host && !str_ends_with($host, '.' . $cookie['domain'])) {
                continue;
            }

            // 存储键区分 hostOnly 与显式 Domain，避免主机 Cookie 与域 Cookie 互相覆盖
            $key = ($cookie['hostOnly'] ? 'host' : 'domain') . '|' . $cookie['domain'] . '|' . $cookie['path'] . '|' . $name;
            if ($cookie['expires'] !== 0 && $cookie['expires'] <= time()) {
                unset($this->cookies[$key]);
                continue;
            }

            $this->cookies[$key] = $cookie;
        }
    }

    public function headerFor(string $host, string $path, bool $secure): string
    {
        $host = strtolower($host);
        $now = time();
        $pairs = [];

        foreach ($this->cookies as $key => $cookie) {
            if ($cookie['expires'] !== 0 && $cookie['expires'] <= $now) {
                unset($this->cookies[$key]);
                continue;
            }
            if ($cookie['secure'] && !$secure) {
                continue;
            }
            if ($cookie['domain'] !== $host) {
                if ($cookie['hostOnly'] || !str_ends_with($host, '.' . $cookie['domain'])) {
                    continue;
                }
            }
            if (!$this->pathMatches($path, $cookie['path'])) {
                continue;
            }
            $pairs[] = $cookie['name'] . '=' . $cookie['value'];
        }

        return implode('; ', $pairs);
    }

    /**
     * RFC 6265 默认路径：请求路径最后一个 / 之前的部分，取不到则 /
     */
    private function defaultPath(string $requestPath): string
    {
        if ($requestPath === '' || !str_starts_with($requestPath, '/')) {
            return '/';
        }

        $pos = strrpos($requestPath, '/');
        if ($pos === false || $pos === 0) {
            return '/';
        }

        return substr($requestPath, 0, $pos);
    }

    /**
     * RFC 6265 路径匹配：完全相等，或 cookie 路径以 / 结尾后作为前缀
     */
    private function pathMatches(string $requestPath, string $cookiePath): bool
    {
        if ($cookiePath === '' || $cookiePath === '/') {
            return str_starts_with($requestPath, '/');
        }

        if ($requestPath === $cookiePath) {
            return true;
        }

        return str_starts_with($requestPath, rtrim($cookiePath, '/') . '/');
    }

    public function clear(): void
    {
        $this->cookies = [];
    }
}
