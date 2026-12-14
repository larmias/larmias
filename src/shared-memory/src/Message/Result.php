<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Message;

use JsonException;
use Larmias\SharedMemory\Exceptions\ClientException;
use Stringable;

use function array_key_exists;
use function is_array;
use function is_scalar;
use function json_decode;
use function json_encode;

/**
 * @phpstan-consistent-constructor
 */
class Result implements Stringable
{
    /**
     * @param bool $silent 静默结果：服务端不发送回包（仅本地控制）
     */
    public function __construct(public mixed $data, public bool $success = true, public ?string $id = null, public bool $silent = false)
    {
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public static function build(mixed $data, bool $success = true, ?string $id = null): string
    {
        $result = new static($data, $success, $id);
        return $result->toString();
    }

    /**
     * @throws ClientException
     */
    public static function parse(string $raw): Result
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new ClientException('Invalid result payload: ' . $e->getMessage(), 0, $e);
        }

        if (! is_array($data) || ! array_key_exists('data', $data)) {
            throw new ClientException('Invalid result payload: data is required');
        }

        $id = isset($data['id']) && is_scalar($data['id']) ? (string) $data['id'] : null;

        return new static($data['data'], (bool) ($data['success'] ?? true), $id);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [
            'data' => $this->data,
            'success' => $this->success,
        ];
        if ($this->id !== null) {
            $result['id'] = $this->id;
        }

        return $result;
    }

    public function toString(): string
    {
        return (string) json_encode(
            $this->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }
}
