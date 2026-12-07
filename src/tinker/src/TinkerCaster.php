<?php

declare(strict_types=1);

namespace Larmias\Tinker;

use Symfony\Component\VarDumper\Caster\Caster;
use Throwable;

class TinkerCaster
{
    /**
     * @var string[]
     */
    private static array $appProperties = [
        'configurationIsCached',
        'environment',
        'environmentFile',
        'isLocal',
        'routesAreCached',
        'runningUnitTests',
        'version',
        'path',
        'basePath',
        'configPath',
        'databasePath',
        'langPath',
        'publicPath',
        'storagePath',
        'bootstrapPath',
    ];

    /**
     * @param object $app
     * @return array
     */
    public static function castApplication(object $app): array
    {
        $results = [];

        foreach (self::$appProperties as $property) {
            try {
                if (!is_callable([$app, $property])) {
                    continue;
                }

                $val = $app->{$property}();

                if (!is_null($val)) {
                    $results[Caster::PREFIX_VIRTUAL . $property] = $val;
                }
            } catch (Throwable) {
            }
        }

        return $results;
    }

    /**
     * @param object $collection
     * @return array
     */
    public static function castCollection(object $collection): array
    {
        return [
            Caster::PREFIX_VIRTUAL . 'all' => $collection->all(),
        ];
    }

    /**
     * @param $stringable
     * @return string[]
     */
    public static function castStringable($stringable): array
    {
        return [
            Caster::PREFIX_VIRTUAL . 'value' => (string)$stringable,
        ];
    }
}