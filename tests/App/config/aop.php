<?php

declare(strict_types=1);

return [
    'include_path' => [dirname(__DIR__, 2) . '/Di/Classes'],
    'exclude_path' => [],
    'runtime_path' => \Larmias\Framework\app()->getRuntimePath(),
    'proxy_class_generate' => true,
    'proxy_class_cache' => false,
    'annotation_handlers' => [],
    'check_syntax' => true,
];