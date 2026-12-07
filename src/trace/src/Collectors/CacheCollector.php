<?php

declare(strict_types=1);

namespace Larmias\Trace\Collectors;

use Larmias\Cache\Events\CacheClear;
use Larmias\Cache\Events\CacheDelete;
use Larmias\Cache\Events\CacheHas;
use Larmias\Cache\Events\CacheMultipleDelete;
use Larmias\Cache\Events\CacheMultipleRead;
use Larmias\Cache\Events\CacheMultipleWrite;
use Larmias\Cache\Events\CacheRead;
use Larmias\Cache\Events\CacheWrite;

class CacheCollector extends BaseCollector
{
    /**
     * @param array $args
     * @return void
     */
    public function beforeHandle(array $args): void
    {
    }

    /**
     * @param array $args
     * @return void
     */
    public function afterHandle(array $args): void
    {
        $this->collect($this->parseEvent($args['event']), true);
    }

    /**
     * @param array $data
     * @return string
     */
    public function format(array $data): string
    {
        $contents = [];
        if (isset($data['driverName'])) {
            $contents[] = '[' . $data['driverName'] . ']';
        }

        $contents[] = $data['command'];
        $contents[] = implode(' ', array_map(fn($value) => is_scalar($value) ? (string)$value : var_export($value, true), array_filter($data['args'], fn($arg) => !is_null($arg))));

        return implode(' ', $contents);
    }

    /**
     * @param object $event
     * @return array
     */
    protected function parseEvent(object $event): array
    {
        $data = ['driverName' => $event->driverName ?? null, 'success' => $event->success ?? null];
        if ($event instanceof CacheRead) {
            $data['command'] = 'get';
            $data['args'] = [$event->key];
            $data['result'] = $event->value;
        } else if ($event instanceof CacheWrite) {
            $data['command'] = 'get';
            $data['args'] = [$event->key, $event->second];
            $data['result'] = $event->success;
        } else if ($event instanceof CacheHas) {
            $data['command'] = 'has';
            $data['args'] = [$event->key];
            $data['result'] = $event->success;
        } else if ($event instanceof CacheDelete) {
            $data['command'] = 'delete';
            $data['args'] = [$event->key];
            $data['result'] = $event->success;
        } else if ($event instanceof CacheMultipleRead) {
            $data['command'] = 'multiple_get';
            $data['args'] = [$event->keys];
            $data['result'] = $event->values;
        } else if ($event instanceof CacheMultipleWrite) {
            $data['command'] = 'multiple_set';
            $data['args'] = [$event->values, $event->seconds];
            $data['result'] = $event->success;
        } else if ($event instanceof CacheMultipleDelete) {
            $data['command'] = 'multiple_delete';
            $data['args'] = [$event->keys];
            $data['result'] = $event->success;
        } else if ($event instanceof CacheClear) {
            $data['command'] = 'clear';
            $data['args'] = [];
            $data['result'] = $event->success;
        }

        return $data;
    }

    /**
     * @return string
     */
    public function getText(): string
    {
        return '缓存';
    }
}