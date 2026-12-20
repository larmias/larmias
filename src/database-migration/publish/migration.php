<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    'connection' => env('MIGRATION_CONNECTION', null),
    'version_table' => 'migrations',
    'migration_paths' => ['database/migrations'],
    'seed_paths' => ['database/seeds'],
    'namespace' => 'Database\Migrations',
    'template' => 'up_down',
    'version_order' => 'creation',
    'table_prefix' => null,
];
