<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Config;

use ArrayAccess;
use Larmias\Contracts\ContainerInterface;
use RuntimeException;

/**
 * Migration configuration interface.
 *
 * @extends ArrayAccess<string, mixed>
 */
interface ConfigInterface extends ArrayAccess
{
    /**
     * Returns the configuration for each environment.
     *
     * This method returns <code>null</code> if no environments exist.
     *
     * @return null|array<string, mixed>
     */
    public function getEnvironments(): ?array;

    /**
     * Returns the configuration for a given environment.
     *
     * This method returns <code>null</code> if the specified environment
     * doesn't exist.
     *
     * @param string $name Environment Name
     * @return null|array<string, mixed>
     */
    public function getEnvironment(string $name): ?array;

    /**
     * Does the specified environment exist in the configuration file?
     *
     * @param string $name Environment Name
     */
    public function hasEnvironment(string $name): bool;

    /**
     * Gets the default environment name.
     *
     * @throws RuntimeException
     */
    public function getDefaultEnvironment(): string;

    /**
     * Get the aliased value from a supplied alias.
     *
     * @param string $alias Alias
     */
    public function getAlias(string $alias): ?string;

    /**
     * Get all the aliased values.
     *
     * @return string[]
     */
    public function getAliases(): array;

    /**
     * Gets the config file path.
     */
    public function getConfigFilePath(): ?string;

    /**
     * Gets the paths to search for migration files.
     *
     * @return string[]
     */
    public function getMigrationPaths(): array;

    /**
     * Gets the paths to search for seed files.
     *
     * @return string[]
     */
    public function getSeedPaths(): array;

    /**
     * Get the template file name.
     */
    public function getTemplateFile(): false|string;

    /**
     * Get the template class name.
     */
    public function getTemplateClass(): false|string;

    /**
     * Get the template style to use, either change or up_down.
     */
    public function getTemplateStyle(): string;

    /**
     * Get the user-provided container for instantiating seeds.
     */
    public function getContainer(): ?ContainerInterface;

    /**
     * Get the data domain array.
     *
     * @return array<string, mixed>
     */
    public function getDataDomain(): array;

    /**
     * Get the version order.
     */
    public function getVersionOrder(): string;

    /**
     * Is version order creation time?
     */
    public function isVersionOrderCreationTime(): bool;

    /**
     * Get the bootstrap file path.
     */
    public function getBootstrapFile(): false|string;

    /**
     * Gets the base class name for migrations.
     *
     * @param bool $dropNamespace return the base migration class name without the namespace
     */
    public function getMigrationBaseClassName(bool $dropNamespace = true): string;

    /**
     * Gets the base class name for seeders.
     *
     * @param bool $dropNamespace return the base seeder class name without the namespace
     */
    public function getSeedBaseClassName(bool $dropNamespace = true): string;

    /**
     * Get the seeder template file name or null if not set.
     */
    public function getSeedTemplateFile(): ?string;
}
