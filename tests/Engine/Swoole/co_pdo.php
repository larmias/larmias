<?php

\Co\run(function () {

    \Swoole\Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

    $pdo = new PDO('mysql:host=127.0.0.1;dbname=larmias_test;charset=utf8mb4', 'root', '123456');
    $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);

    go(function () use ($pdo) {
        // 执行查询
        $stmt = $pdo->query('SELECT * FROM t_user');
        $results = $stmt->fetch(PDO::FETCH_ASSOC);
        print_r($results);
    });

    go(function () use ($pdo) {
        // 执行查询
        $stmt = $pdo->query('select sleep(1)');
        $results = $stmt->fetch(PDO::FETCH_ASSOC);
        print_r($results);
    });

    while (true) {
        echo date('Y-m-d H:i:s') . PHP_EOL;
        sleep(1);
    }
});