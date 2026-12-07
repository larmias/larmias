<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    'default' => env('FILE_DRIVER', 'local'),
    'storage' => [
        'local' => [
            'driver' => \Larmias\FileSystem\Factory\LocalAdapterFactory::class,
            'root' => __DIR__ . '/../../runtime',
        ],
        'oss' => [
            'driver' => \Larmias\FileSystem\Factory\OssAdapterFactory::class,
            'accessId' => env('OSS_ACCESS_ID'),
            'accessSecret' => env('OSS_ACCESS_SECRET'),
            'bucket' => env('OSS_BUCKET'),
            'endpoint' => env('OSS_ENDPOINT'),
            // 'timeout' => 3600,
            // 'connectTimeout' => 10,
            // 'isCName' => false,
            // 'token' => null,
            // 'proxy' => null,
        ],
    ],
];