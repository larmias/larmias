<?php

declare(strict_types=1);

return [
    // see https://github.com/bobthecow/psysh/wiki/Config-options
    'usePcntl' => false,

    // Commands to include in the tinker shell.
    'command_white_list' => ['list'],

    // This option allows you to add additional commands that should be available within the Tinker environment. Once the command is in this array you may execute the command in Tinker using its name.
    'commands' => [],

    'alias' => [],

    'dont_alias' => [],

    'casters' => [
        // CLASS => CasterCallback,
    ],
];