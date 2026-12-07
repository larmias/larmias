<?php

declare(strict_types=1);

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Di\Container;
use Larmias\Framework\Application;
use Larmias\Support\ScanHandler\ProcScanHandler;

ini_set('display_errors', 'on');
ini_set('display_startup_errors', 'on');
ini_set('memory_limit', '1G');

error_reporting(E_ALL);

if (!defined('LARMIAS_BASE_PATH')) {
    define('LARMIAS_BASE_PATH', dirname(__DIR__) . '/src');
}
if (!defined('LARMIAS_RUNTIME_PATH') && getenv(ProcScanHandler::SCAN_PROC_WORKER) === 'true') {
    $parentRuntime = getenv('LARMIAS_TEST_RUNTIME_PATH');
    if ($parentRuntime !== false) {
        define('LARMIAS_RUNTIME_PATH', $parentRuntime);
    }
}
if (!defined('LARMIAS_RUNTIME_PATH')) {
    $runtime = sys_get_temp_dir() . '/larmias-phpunit-' . bin2hex(random_bytes(12));
    if (!mkdir($runtime, 0700)) {
        throw new RuntimeException('Cannot create test runtime directory');
    }
    define('LARMIAS_RUNTIME_PATH', $runtime);
    $owner = getmypid();
    register_shutdown_function(static function () use ($owner, $runtime): void {
        if (getmypid() === $owner) {
            (new \Larmias\Support\FileSystem())->deleteDirectory($runtime);
        }
    });
}
if (!defined('LARMIAS_COMPOSER_FILE')) {
    define('LARMIAS_COMPOSER_FILE', dirname(LARMIAS_BASE_PATH) . '/composer.json');
}

$container = ApplicationContext::setContainer(Container::getInstance()->bind([
    ApplicationInterface::class => Application::class,
]));

/** @var ApplicationInterface $app */
$app = $container->make(ApplicationInterface::class, ['rootPath' => __DIR__ . DIRECTORY_SEPARATOR . 'App']);

$app->setRuntimePath(LARMIAS_RUNTIME_PATH);
putenv('LARMIAS_TEST_RUNTIME_PATH=' . LARMIAS_RUNTIME_PATH);
$app->discover();

if (getenv('LARMIAS_TEST_ENGINE') === 'none') {
    foreach ([
                 \Larmias\Di\Providers\DiServiceProvider::class,
                 \Larmias\Dispatcher\Providers\DispatcherServiceProvider::class,
                 \Larmias\JsonRpc\Providers\JsonRpcServiceProvider::class,
             ] as $provider) {
        (new $provider($container))->register();
    }
    // Discovery generates the proxy map in its child process.
    $scanner = $container->make(\Larmias\Contracts\Di\ClassScannerInterface::class, [
        'config' => require __DIR__ . '/App/config/aop.php',
    ], true);
    $scanner->scan();
}

return $app;