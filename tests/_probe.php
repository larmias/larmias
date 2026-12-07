<?php
require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/bootstrap.php';
$c = Larmias\Context\ApplicationContext::getContainer();
$cfg = $c->get(Larmias\Contracts\ConfigInterface::class);
echo 'config files keys: ', implode(',', array_keys((array) $cfg->get(null, []))), PHP_EOL;
echo 'ai: ', json_encode(array_keys((array) $cfg->get('ai', []))), PHP_EOL;
echo 'ai.providers: ', json_encode(array_keys((array) $cfg->get('ai.providers', []))), PHP_EOL;
echo 'cache: ', json_encode(array_keys((array) $cfg->get('cache', []))), PHP_EOL;
echo 'cache.stores: ', json_encode(array_keys((array) $cfg->get('cache.stores', []))), PHP_EOL;
echo 'app config path: ', $app->getConfigPath(), PHP_EOL;
