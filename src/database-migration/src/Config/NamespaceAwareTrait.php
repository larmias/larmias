<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Config;

/**
 * Trait implemented NamespaceAwareInterface.
 */
trait NamespaceAwareTrait
{
    /**
     * Gets the paths to search for migration files.
     *
     * @return string[]
     */
    abstract public function getMigrationPaths(): array;

    /**
     * Gets the paths to search for seed files.
     *
     * @return string[]
     */
    abstract public function getSeedPaths(): array;

    /**
     * Get Migration Namespace associated with path.
     *
     * @param string $path Path
     */
    public function getMigrationNamespaceByPath(string $path): ?string
    {
        $paths = $this->getMigrationPaths();

        return $this->searchNamespace($path, $paths);
    }

    /**
     * Get Seed Namespace associated with path.
     *
     * @param string $path Path
     */
    public function getSeedNamespaceByPath(string $path): ?string
    {
        $paths = $this->getSeedPaths();

        return $this->searchNamespace($path, $paths);
    }

    /**
     * Search $needle in $haystack and return key associate with him.
     *
     * @param string $needle Needle
     * @param string[] $haystack Haystack
     */
    protected function searchNamespace(string $needle, array $haystack): ?string
    {
        $needle = $this->normalizeNamespacePath($needle);

        foreach ($haystack as $key => $path) {
            if (! is_string($path)) {
                continue;
            }
            if ($this->normalizeNamespacePath($path) !== $needle) {
                continue;
            }
            if (is_string($key)) {
                return trim($key, '\\');
            }
        }

        return null;
    }

    /**
     * Normalize a path for cross-platform comparison (notably Windows separators).
     */
    protected function normalizeNamespacePath(string $path): string
    {
        $real = realpath($path);
        $path = str_replace('\\', '/', $real !== false ? $real : $path);

        return $path !== '/' ? rtrim($path, '/') : '/';
    }
}
