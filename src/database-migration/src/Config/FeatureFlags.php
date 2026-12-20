<?php

declare(strict_types=1);

/**
 * MIT License
 * For full license information, please view the LICENSE file that was distributed with this source code.
 */

namespace Larmias\Database\Migration\Config;

/**
 * Class to hold features flags to toggle breaking changes in database migrations.
 *
 * New flags should be added very sparingly.
 */
class FeatureFlags
{
    /**
     * @var bool Should migrations create unsigned primary keys by default?
     */
    public static bool $unsignedPrimaryKeys = true;

    /**
     * @var bool Should migrations create columns NULL by default?
     */
    public static bool $columnNullDefault = true;

    /**
     * @var bool should migrations create datetime columns for addTimestamps instead of timestamp?
     *           Also affects start_time and end_time column types in schema table
     */
    public static bool $addTimestampsUseDateTime = false;

    /**
     * Reset all feature flags to their defaults.
     */
    public static function reset(): void
    {
        self::$unsignedPrimaryKeys = true;
        self::$columnNullDefault = true;
        self::$addTimestampsUseDateTime = false;
    }

    /**
     * Set the feature flags from the `feature_flags` section of the overall
     * config.
     *
     * @param array<string, mixed> $config The `feature_flags` section of the config
     */
    public static function setFlagsFromConfig(array $config): void
    {
        self::reset();
        if (isset($config['unsigned_primary_keys'])) {
            self::$unsignedPrimaryKeys = (bool) $config['unsigned_primary_keys'];
        }
        if (isset($config['column_null_default'])) {
            self::$columnNullDefault = (bool) $config['column_null_default'];
        }
        if (isset($config['add_timestamps_use_datetime'])) {
            self::$addTimestampsUseDateTime = (bool) $config['add_timestamps_use_datetime'];
        }
    }
}
