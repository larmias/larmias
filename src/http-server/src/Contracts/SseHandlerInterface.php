<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Contracts;

use Stringable;

interface SseHandlerInterface
{
    /**
     * @param string|Stringable $data
     * @return bool
     */
    public function write(string|Stringable $data): bool;

    /**
     * @param string|Stringable|array $data
     * @return bool
     */
    public function send(string|Stringable|array $data): bool;

    /**
     * @param string|Stringable $data
     * @return void
     */
    public function end(string|Stringable $data = ''): void;

    /**
     * @return bool
     */
    public function isEnd(): bool;
}