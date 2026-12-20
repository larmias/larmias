<?php

declare(strict_types=1);

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Coroutine\Providers\CoroutineServiceProvider;
use Larmias\Di\Container;
use Larmias\Facade\Providers\FacadeServiceProvider;
use Larmias\Framework\Application;
use Larmias\Support\FileSystem;
use Larmias\Support\ScanHandler\ProcScanHandler;
use LarmiasTest\Database\ArrayContext;

ini_set('display_errors', 'on');
ini_set('display_startup_errors', 'on');
ini_set('memory_limit', '1G');

error_reporting(E_ALL);

if (! defined('LARMIAS_BASE_PATH')) {
    define('LARMIAS_BASE_PATH', dirname(__DIR__) . '/src');
}
// 测试 runtime 固定到 tests/App/runtime
if (! defined('LARMIAS_RUNTIME_PATH')) {
    $parentRuntime = getenv('LARMIAS_TEST_RUNTIME_PATH');
    $runtime = ($parentRuntime !== false && $parentRuntime !== '')
        ? $parentRuntime
        : __DIR__ . '/App/runtime';
    define('LARMIAS_RUNTIME_PATH', $runtime);
}
$runtime = LARMIAS_RUNTIME_PATH;
if (! is_dir($runtime) && ! mkdir($runtime, 0775, true) && ! is_dir($runtime)) {
    throw new RuntimeException('Cannot create test runtime directory: ' . $runtime);
}

// 每次启动只刷新 discover 产物，保证服务发现/代理映射是最新的
if (getenv(ProcScanHandler::SCAN_PROC_WORKER) !== 'true' && getenv('LARMIAS_TEST_DISCOVER') === 'true') {
    $fileSystem = new FileSystem();
    foreach (['services.php', 'proxyClassMap.php'] as $file) {
        $path = $runtime . DIRECTORY_SEPARATOR . $file;
        if (is_file($path)) {
            @unlink($path);
        }
    }
    $proxyDir = $runtime . DIRECTORY_SEPARATOR . 'proxy';
    if (is_dir($proxyDir)) {
        $fileSystem->deleteDirectory($proxyDir);
    }
    unset($fileSystem);
}
if (! defined('LARMIAS_COMPOSER_FILE')) {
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
    // 没有引擎 worker 时补齐默认 Context 绑定，避免 Trace 监听器等依赖在本地调试（APP_DEBUG=true）下无法实例化
    if (! $container->has(ContextInterface::class)) {
        $container->bind(ContextInterface::class, new ArrayContext());
    }
    $app->initialize();
} else {
    // 引擎 worker 内不做完整 boot（会干扰引擎生命周期），只补齐协程测试所需的
    // 门面容器与协程契约绑定
    (new FacadeServiceProvider($container))->register();
    (new CoroutineServiceProvider($container))->register();
}

return $app;
