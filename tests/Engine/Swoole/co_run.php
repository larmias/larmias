<?php

\Co\run(function () {
    echo 'task start...' . PHP_EOL;

    go(function () {
        echo 1 . PHP_EOL;
        while (true) {
            echo 1 . PHP_EOL;
            \Co\System::sleep(1);
        }
    });

    while (true) {
        echo 2 . PHP_EOL;
        \Co\System::sleep(1);
    }


    echo 'task end...' . PHP_EOL;
});