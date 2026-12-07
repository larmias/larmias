<?php

use Swoole\Runtime;
use function Swoole\Coroutine\run;

Runtime::enableCoroutine(SWOOLE_HOOK_ALL);
run(function () {
    $file = new FilesystemIterator(str_replace('\\', '/', __DIR__));
});