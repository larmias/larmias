<?php

use Larmias\Contracts\ApplicationInterface;

ini_set('display_errors', 'on');
ini_set('display_startup_errors', 'on');
ini_set('memory_limit', '1G');

require __DIR__ . '/../vendor/autoload.php';

/** @var ApplicationInterface $app */
$app = require __DIR__ . '/bootstrap.php';

return $app;