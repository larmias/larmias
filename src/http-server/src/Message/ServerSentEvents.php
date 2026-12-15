<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Message;

use Stringable;
use function is_array;
use function json_encode;
use function json_last_error_msg;
use function preg_split;
use function str_replace;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

class ServerSentEvents implements Stringable
{
    /**
     * @param array $data
     */
    public function __construct(protected array $data = [])
    {
    }

    /**
     * @param array $data
     * @return ServerSentEvents
     */
    public static function make(array $data = []): ServerSentEvents
    {
        return new static($data);
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->toString();
    }

    /**
     * @return string
     */
    public function toString(): string
    {
        $buffer = '';
        $data = $this->data;
        if (isset($data['comment'])) {
            foreach ($this->getLines($data['comment']) as $line) {
                $buffer .= ': ' . $line . "\n";
            }
        }
        if (isset($data['event'])) {
            $buffer .= 'event: ' . $this->normalizeField($data['event']) . "\n";
        }
        if (isset($data['id'])) {
            $buffer .= 'id: ' . $this->normalizeField($data['id']) . "\n";
        }
        if (isset($data['retry'])) {
            $buffer .= 'retry: ' . $this->normalizeField($data['retry']) . "\n";
        }
        if (isset($data['data'])) {
            foreach ($this->getLines($data['data']) as $line) {
                $buffer .= 'data: ' . $line . "\n";
            }
        }
        return $buffer . "\n";
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    protected function getLines(mixed $value): array
    {
        if (is_array($value)) {
            $encoded = json_encode(
                $value,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR
            );
            $value = $encoded === false ? json_last_error_msg() : $encoded;
        }

        $value = str_replace(["\r\n", "\r"], "\n", (string)$value);
        return preg_split('/\n/', $value) ?: [''];
    }

    /**
     * @param mixed $value
     * @return string
     */
    protected function normalizeField(mixed $value): string
    {
        return str_replace(["\r", "\n"], '', (string)$value);
    }
}
