<?php

declare(strict_types=1);

return [
    'handler' => [
        'http' => [
            \Larmias\VarDumper\Exceptions\Handler\VarDumperExceptionHandler::class,
        ]
    ],
    'ignore_vars' => [
    ]
];