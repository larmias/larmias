<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

use function array_map;
use function array_shift;
use function explode;
use function filter_var;
use function implode;
use function ltrim;
use function preg_match;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strrpos;
use function strtolower;
use function strtotime;
use function substr;
use function time;
use function trim;
use function usort;

use const FILTER_VALIDATE_IP;
use const PHP_INT_MAX;

/**
 * 实例级内存 Cookie 存储，只处理 name/value/domain/path/expires/max-age/secure.
 */
final class CookieJar
{
    /**
     * @var array<string, array{name: string, value: string, domain: string, hostOnly: bool, path: string, expires: int, secure: bool, created: int}>
     */
    private array $cookies = [];

    private int $sequence = 0;

    /**
     * @param string[] $setCookieHeaders 响应里的全部 Set-Cookie 头
     * @param bool $secure 当前响应是否通过安全通道（HTTPS）传输
     */
    public function store(array $setCookieHeaders, string $host, string $path, bool $secure = true): void
    {
        $host = $this->normalizeHost($host);
        $hostKey = $host;
        $hostIsIp = filter_var($hostKey, FILTER_VALIDATE_IP) !== false;
        $now = time();

        foreach ($setCookieHeaders as $header) {
            $parts = array_map('trim', explode(';', $header));
            $pair = array_shift($parts);
            if (! str_contains($pair, '=')) {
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
                'created' => 0,
            ];
            $hasMaxAge = false;
            $invalidExpires = false;
            $invalid = false;

            foreach ($parts as $part) {
                if (! str_contains($part, '=')) {
                    if (strcasecmp($part, 'Secure') === 0) {
                        $cookie['secure'] = true;
                    }
                    continue;
                }

                [$key, $val] = explode('=', $part, 2);
                $key = strtolower(trim($key));
                $val = trim($val);

                if ($key === 'domain') {
                    $domain = strtolower(ltrim($val, '.'));
                    if ($domain === '') {
                        $invalid = true;
                        continue;
                    }
                    $cookie['domain'] = $domain;
                    // 显式指定 Domain 时即使等于当前主机也按域 Cookie 处理
                    $cookie['hostOnly'] = false;
                } elseif ($key === 'path') {
                    $cookie['path'] = str_starts_with($val, '/') ? $val : $this->defaultPath($path);
                } elseif ($key === 'max-age') {
                    if (preg_match('/^-?[0-9]+$/', $val) === 1) {
                        $cookie['expires'] = $this->maxAgeExpires($val, $now);
                        $hasMaxAge = true;
                    }
                } elseif ($key === 'expires' && ! $hasMaxAge) {
                    // RFC 6265：同时存在时 Max-Age 优先，Expires 只能在其缺失或非法时生效
                    $timestamp = strtotime($val);
                    if ($timestamp === false) {
                        $invalidExpires = true;
                    } else {
                        $cookie['expires'] = $timestamp;
                    }
                }
            }

            if ($invalid) {
                continue;
            }

            // Expires 解析不了又没有被 Max-Age 覆盖时，失效时间未知，
            // 落库会变成永不过期的会话 cookie，直接丢弃更安全
            if ($invalidExpires && ! $hasMaxAge) {
                continue;
            }

            // 只允许安全响应设置 Secure Cookie
            if ($cookie['secure'] && ! $secure) {
                continue;
            }

            if (! $cookie['hostOnly']) {
                $domain = $cookie['domain'];
                if ($hostIsIp) {
                    // IP 主机只允许 Host-Only Cookie，不允许 Domain 属性扩大作用域
                    if ($domain !== $hostKey) {
                        continue;
                    }
                    $cookie['hostOnly'] = true;
                    $cookie['domain'] = $host;
                } else {
                    // 拒绝空域和单段公共后缀，例如把 Domain 写成 com
                    if (! str_contains($domain, '.') || ($domain !== $host && ! str_ends_with($host, '.' . $domain))) {
                        continue;
                    }
                }
            }

            // 存储身份只由 Name + Domain + Path 决定，hostOnly 只是属性
            $key = $cookie['domain'] . '|' . $cookie['path'] . '|' . $name;
            if ($cookie['expires'] !== 0 && $cookie['expires'] <= $now) {
                unset($this->cookies[$key]);
                continue;
            }

            $existing = $this->cookies[$key] ?? null;
            $cookie['created'] = $existing['created'] ?? ++$this->sequence;
            $this->cookies[$key] = $cookie;
        }
    }

    public function headerFor(string $host, string $path, bool $secure): string
    {
        $host = $this->normalizeHost($host);
        $now = time();
        $selected = [];

        foreach ($this->cookies as $key => $cookie) {
            if ($cookie['expires'] !== 0 && $cookie['expires'] <= $now) {
                unset($this->cookies[$key]);
                continue;
            }
            if ($cookie['secure'] && ! $secure) {
                continue;
            }
            if ($cookie['domain'] !== $host) {
                if ($cookie['hostOnly'] || ! str_ends_with($host, '.' . $cookie['domain'])) {
                    continue;
                }
            }
            if (! $this->pathMatches($path, $cookie['path'])) {
                continue;
            }
            $selected[] = $cookie;
        }

        usort($selected, static function (array $a, array $b): int {
            $length = strlen($b['path']) <=> strlen($a['path']);
            return $length !== 0 ? $length : ($a['created'] <=> $b['created']);
        });

        $pairs = [];
        foreach ($selected as $cookie) {
            $pairs[] = $cookie['name'] . '=' . $cookie['value'];
        }

        return implode('; ', $pairs);
    }

    public function clear(): void
    {
        $this->cookies = [];
    }

    private function normalizeHost(string $host): string
    {
        return trim(strtolower($host), '[]');
    }

    /**
     * RFC 6265 Max-Age：只接受可选负号加十进制数字，并避免整数溢出.
     */
    private function maxAgeExpires(string $value, int $now): int
    {
        $negative = str_starts_with($value, '-');
        $digits = ltrim($value, '-');
        if (strlen($digits) > 18) {
            return $negative ? 1 : PHP_INT_MAX;
        }

        $seconds = (int) $value;
        if ($seconds >= 0) {
            return $seconds > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $seconds;
        }

        $expires = $now + $seconds;
        return $expires <= 0 ? 1 : $expires;
    }

    /**
     * RFC 6265 默认路径：请求路径最后一个 / 之前的部分，取不到则 /.
     */
    private function defaultPath(string $requestPath): string
    {
        if ($requestPath === '' || ! str_starts_with($requestPath, '/')) {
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
}
