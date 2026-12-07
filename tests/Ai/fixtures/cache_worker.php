<?php

declare(strict_types=1);

require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Persistence\CachePersistence;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\File;
use Larmias\Di\Container;
use NeuronAI\Chat\Messages\UserMessage;

[, $dir, $id] = $argv;
$cache = new Cache(new File(new Container(), ['path' => $dir]));
$flow = new CachePersistence($cache);
$won = $flow->writeIfUnchanged('flow', 'control', 'initial', ['control' => 'worker-' . $id]);
$history = new CacheMessageStore($cache);
$history->append('thread', (new UserMessage('duplicate'))->setId('same'));
$history->append('thread', new UserMessage($id));
echo (int) $won;
