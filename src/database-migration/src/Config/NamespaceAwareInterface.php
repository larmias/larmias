<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Config;

/**
 * Config aware getNamespaceByPath method.
 */
interface NamespaceAwareInterface
{
    /**
     * Get Migration Namespace associated with path.
     *
     * @param string $path Path
     */
    public function getMigrationNamespaceByPath(string $path): ?string;

    /**
     * Get Seed Namespace associated with path.
     *
     * @param string $path Path
     */
    public function getSeedNamespaceByPath(string $path): ?string;
}
