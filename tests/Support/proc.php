<?php

if (getenv('SCAN_PROC_WORKER')) {
    echo 'SCAN_PROC_WORKER';
    exit(0);
}

$proc = proc_open([PHP_BINARY, './proc.php'], [0 => STDIN, 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
    $pipes,
    null,
    ['SCAN_PROC_WORKER' => 'true']);

$output = '';
do {
    $output .= fread($pipes[1], 8192);
} while (!feof($pipes[1]));

if (proc_close($proc) !== 0) {
    echo $output;
    exit(-1);
}