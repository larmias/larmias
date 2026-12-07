<?php

declare(strict_types=1);

namespace Larmias\Cache\Driver;

use Larmias\Codec\Packer\PhpSerializerPacker;
use Throwable;
use FilesystemIterator;
use UnexpectedValueException;
use ErrorException;
use function is_null;
use function is_file;
use function dirname;
use function is_dir;
use function mkdir;
use function time;
use function file_put_contents;
use function clearstatcache;
use function rmdir;
use function hash;
use function hash_algos;
use function in_array;
use function file_get_contents;
use function sys_get_temp_dir;
use function unlink;
use function fopen;
use function flock;
use function fclose;
use function ftruncate;
use function fwrite;
use function fflush;
use function rewind;
use function stream_get_contents;
use const DIRECTORY_SEPARATOR;
use const LOCK_EX;
use const LOCK_UN;

class File extends Driver implements \Larmias\Contracts\Cache\AtomicStringStoreInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'expire' => 0,
        'path' => null,
        'packer' => PhpSerializerPacker::class,
        'prefix' => '',
        'tag_prefix' => 'tag:',
        'cache_sub_dir' => false,
        'hash_type' => 'md5',
    ];

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function get($key, $default = null): mixed
    {
        $key = $this->validateKey($key);
        $cache = $this->getCache($key);
        return is_null($cache) ? $default : $cache['data'];
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param int|\DateTimeInterface|\DateInterval $ttl
     * @return bool
     */
    public function set($key, $value, $ttl = null): bool
    {
        $key = $this->validateKey($key);
        if (is_null($ttl)) {
            $ttl = $this->config['expire'];
        }
        $ttl = $this->secondsUntil($ttl);
        if ($this->ttlExpired($ttl)) {
            return $this->delete($key);
        }

        $file = $this->getCacheKey($key);
        if (!is_file($file)) {
            $dirname = dirname($file);
            is_dir($dirname) || mkdir($dirname, 0755, true);
        }
        $cache['create_time'] = time();
        $cache['expire_time'] = $ttl;
        $cache['data'] = $value;
        file_put_contents($file, $this->packer->pack($cache), LOCK_EX);
        clearstatcache();
        return true;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function delete($key): bool
    {
        $key = $this->validateKey($key);
        $file = $this->getCacheKey($key);
        return $this->unlink($file);
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        $dirname = $this->getPath();
        if ($this->config['prefix']) {
            $dirname .= DIRECTORY_SEPARATOR . $this->getPathPrefix();
        }
        $result = $this->rmDir($dirname);
        clearstatcache();
        return $result;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function has($key): bool
    {
        $key = $this->validateKey($key);
        return $this->getCache($key) !== null;
    }

    /**
     * 读改写必须在同一个文件锁内完成，否则并发调用会读到同一个旧值而互相覆盖
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function increment(string $key, int $step = 1): ?int
    {
        $key = $this->validateKey($key);
        $file = $this->getCacheKey($key);
        $dirname = dirname($file);

        if (!is_dir($dirname) && !mkdir($dirname, 0755, true) && !is_dir($dirname)) {
            return null;
        }

        $handle = @fopen($file, 'c+b');

        if ($handle === false) {
            return null;
        }

        try {
            if (!flock($handle, LOCK_EX)) {
                return null;
            }

            $cache = $this->readCacheHandle($handle);
            $value = is_array($cache) && isset($cache['data']) ? (int)$cache['data'] : 0;
            $expire = is_array($cache) ? (int)($cache['expire_time'] ?? 0) : 0;

            // 已过期的时间从零开始计数
            if ($expire !== 0 && isset($cache['create_time']) && time() > $cache['create_time'] + $expire) {
                $value = 0;
            }

            $value += $step;

            $payload = $this->packer->pack([
                'create_time' => time(),
                'expire_time' => $expire,
                'data' => $value,
            ]);

            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $payload);
            fflush($handle);
            clearstatcache();

            return $value;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * 从已加锁的句柄读取缓存内容
     * @param resource $handle
     * @return mixed
     */
    protected function readCacheHandle(mixed $handle): mixed
    {
        rewind($handle);
        $contents = (string)stream_get_contents($handle);

        if ($contents === '') {
            return null;
        }

        try {
            return $this->packer->unpack($contents);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function decrement(string $key, int $step = 1): ?int
    {
        return $this->increment($key, -$step);
    }

    /**
     * 获取缓存文件路径
     * @param string $key
     * @return string
     */
    public function getCacheKey(string $key): string
    {
        $this->validateKey($key);
        if ($this->config['hash_type']) {
            if (!in_array($this->config['hash_type'], hash_algos(), true)) {
                throw new \InvalidArgumentException(sprintf('Unsupported cache hash algorithm [%s].', $this->config['hash_type']));
            }
            $key = hash($this->config['hash_type'], $key);
        } else {
            $key = rawurlencode($key);
        }

        if ($this->config['cache_sub_dir']) {
            $key = substr($key, 0, 2) . DIRECTORY_SEPARATOR . $key;
        }

        if ($this->config['prefix']) {
            $key = $this->getPathPrefix() . DIRECTORY_SEPARATOR . $key;
        }

        return $this->getPath() . DIRECTORY_SEPARATOR . $key;
    }

    protected function getPathPrefix(): string
    {
        return rawurlencode((string)$this->config['prefix']);
    }

    /**
     * @return string
     */
    protected function getPath(): string
    {
        if (is_null($this->config['path'])) {
            $this->config['path'] = sys_get_temp_dir();
        }
        return $this->config['path'];
    }

    /**
     * 获取缓存数据
     * @param string $key
     * @return mixed
     */
    protected function getCache(string $key): mixed
    {
        $file = $this->getCacheKey($key);
        if (!is_file($file)) {
            return null;
        }
        try {
            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
                throw new ErrorException($message, 0, $severity, $file, $line);
            });
            $cache = $this->packer->unpack(file_get_contents($file));
        } catch (Throwable) {
            $this->unlink($file);
            clearstatcache();
            return null;
        } finally {
            restore_error_handler();
        }
        if (!is_array($cache) || !array_key_exists('create_time', $cache) || !array_key_exists('expire_time', $cache) || !array_key_exists('data', $cache)) {
            $this->unlink($file);
            clearstatcache();
            return null;
        }
        if ($cache['expire_time'] != 0) {
            $expireTime = $cache['create_time'] + $cache['expire_time'];
            if (time() > $expireTime) {
                $dirname = dirname($file);
                $this->unlink($file);
                if ($this->config['cache_sub_dir'] && is_dir($dirname)) {
                    rmdir($dirname);
                }
                clearstatcache();
                return null;
            }
        }
        return $cache;
    }


    /**
     * 判断文件是否存在后，删除
     * @param string $path
     * @return bool
     */
    protected function unlink(string $path): bool
    {
        if (!is_file($path)) {
            return true;
        }

        try {
            return unlink($path);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 删除文件夹
     * @param $dirname
     * @return bool
     */
    protected function rmdir($dirname): bool
    {
        if (!is_dir($dirname)) {
            return true;
        }

        try {
            $items = new FilesystemIterator($dirname);
        } catch (UnexpectedValueException) {
            return false;
        }

        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $this->rmdir($item->getPathname());
            } else {
                $this->unlink($item->getPathname());
            }
        }

        try {
            rmdir($dirname);
        } catch (Throwable) {
            return false;
        }

        return true;
    }

    public function readAtomic(string $key): ?string
    {
        $file = $this->getCacheKey($key);
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return null;
        }
        $bytes = @file_get_contents($file);
        if ($bytes === false) {
            clearstatcache(true, $file);
            if (!is_file($file)) {
                return null;
            }
            throw new \RuntimeException('Cannot read cache file ' . $file);
        }
        $entry = $this->packer->unpack($bytes);
        if ($entry['expire_time'] && time() > $entry['create_time'] + $entry['expire_time']) {
            return null;
        }
        return $entry['data'];
    }

    public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
    {
        $file = $this->getCacheKey($key);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create cache directory ' . $dir);
        }
        // Stable lock stripes survive deletion and atomic replacement of data files.
        $lock = fopen($dir . '/.cas-' . substr(md5($file), 0, 2), 'c+b');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open cache lock.');
        }
        $tmp = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException('Cannot acquire cache lock.');
            }
            if ($this->readAtomic($key) !== $expected) {
                return false;
            }
            if ($replacement === null) {
                if (!$this->unlink($file)) {
                    throw new \RuntimeException('Cannot delete cache file ' . $file);
                }
                return true;
            }
            $bytes = $this->packer->pack(['create_time' => time(), 'expire_time' => $ttl, 'data' => $replacement]);
            $tmp = tempnam($dir, '.cas-write-');
            if ($tmp === false || file_put_contents($tmp, $bytes) !== strlen($bytes) || !rename($tmp, $file)) {
                throw new \RuntimeException('Cannot replace cache file ' . $file);
            }
            $tmp = null;
            return true;
        } finally {
            if (is_string($tmp)) {
                @unlink($tmp);
            }
            fclose($lock);
        }
    }
}
