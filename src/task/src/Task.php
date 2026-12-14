<?php

declare(strict_types=1);

namespace Larmias\Task;

use Closure;
use JsonSerializable;
use Larmias\Task\Exceptions\TaskException;
use Opis\Closure as Opis;

use function array_is_list;
use function array_key_exists;
use function base64_decode;
use function bin2hex;
use function get_class;
use function get_debug_type;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function random_bytes;
use function sprintf;

/**
 * @phpstan-consistent-constructor
 */
class Task implements JsonSerializable
{
    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @param array<array-key, mixed> $args
     * @throws TaskException
     */
    public function __construct(protected array|Closure|string $handler, protected array $args = [], protected int $priority = 1, protected ?string $id = null)
    {
        if ($this->id === null || $this->id === '') {
            $this->id = bin2hex(random_bytes(16));
        }
        self::assertHandler($handler);
        self::assertSerializableArgs($args);
    }

    /**
     * @param array<string, mixed> $data
     * @throws TaskException
     */
    public static function parse(array $data): static
    {
        if (! array_key_exists('handler', $data)) {
            throw new TaskException('Task handler is required');
        }

        if (array_key_exists('args', $data) && ! is_array($data['args'])) {
            throw new TaskException('Task args must be an array');
        }

        if (array_key_exists('priority', $data) && ! is_int($data['priority'])) {
            throw new TaskException('Task priority must be an integer');
        }

        if (array_key_exists('id', $data) && $data['id'] !== null && ! is_string($data['id'])) {
            throw new TaskException('Task id must be a string or null');
        }

        $handler = $data['handler'];
        if (is_array($handler) && array_key_exists('type', $handler)) {
            if ($handler['type'] === 'closure') {
                $handler = self::parseClosure($handler);
            } else {
                if (! array_key_exists('handler', $handler)) {
                    throw new TaskException('Task handler payload is malformed');
                }
                $handler = $handler['handler'];
            }
        }

        if (! is_string($handler) && ! is_array($handler) && ! $handler instanceof Closure) {
            throw new TaskException('Task handler must be a string, array or closure');
        }

        return new static(
            $handler,
            $data['args'] ?? [],
            $data['priority'] ?? 1,
            $data['id'] ?? null,
        );
    }

    public function getId(): string
    {
        return (string) $this->id;
    }

    public function setId(string $id): self
    {
        $this->id = $id;
        return $this;
    }

    /**
     * @return array<array-key, mixed>|Closure|string
     */
    public function getHandler(): array|Closure|string
    {
        return $this->handler;
    }

    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @throws TaskException
     */
    public function setHandler(array|Closure|string $handler): self
    {
        self::assertHandler($handler);
        $this->handler = $handler;
        return $this;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getArgs(): array
    {
        return $this->args;
    }

    /**
     * @param array<array-key, mixed> $args
     * @throws TaskException
     */
    public function setArgs(array $args): self
    {
        self::assertSerializableArgs($args);
        $this->args = $args;
        return $this;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): self
    {
        $this->priority = $priority;
        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $handler = ['type' => 'mixed', 'handler' => $this->handler];
        if (is_string($handler['handler'])) {
            $handler['type'] = 'string';
        } elseif ($handler['handler'] instanceof Closure) {
            $handler['type'] = 'closure';
            $handler['version'] = 4;
            $handler['handler'] = base64_encode(Opis\serialize($handler['handler']));
        }

        return [
            'id' => $this->id,
            'handler' => $handler,
            'args' => $this->args,
            'priority' => $this->priority,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     * @throws TaskException
     */
    protected static function parseClosure(array $payload): Closure
    {
        if (! isset($payload['handler']) || ! is_string($payload['handler'])) {
            throw new TaskException('Invalid serialized closure format');
        }

        $version = $payload['version'] ?? 3;
        if ($version === 3) {
            $handler = Opis\v3_unserialize($payload['handler']);
        } elseif ($version === 4) {
            $bytes = base64_decode($payload['handler'], true);
            if ($bytes === false) {
                throw new TaskException('Invalid base64 encoded closure payload');
            }
            $handler = Opis\unserialize($bytes);
        } else {
            throw new TaskException('Unsupported serialized closure version: ' . (string) $version);
        }

        if (! $handler instanceof Closure) {
            throw new TaskException('Expected a closure handler');
        }

        return $handler;
    }

    /**
     * @param array<array-key, mixed>|Closure|string $handler
     * @throws TaskException
     */
    protected static function assertHandler(array|Closure|string $handler): void
    {
        if ($handler instanceof Closure || is_string($handler)) {
            if (is_string($handler) && $handler === '') {
                throw new TaskException('Task handler cannot be empty');
            }
            return;
        }

        if (! array_is_list($handler) || count($handler) !== 2 || ! is_string($handler[0] ?? null) || ! is_string($handler[1] ?? null)) {
            throw new TaskException('Task handler array must be [class, method]');
        }
    }

    /**
     * @param array<array-key, mixed> $args
     * @throws TaskException
     */
    protected static function assertSerializableArgs(array $args): void
    {
        foreach ($args as $key => $value) {
            self::assertSerializableValue($value, 'args.' . $key);
        }
    }

    /**
     * @throws TaskException
     */
    protected static function assertSerializableValue(mixed $value, string $path): void
    {
        if ($value === null || is_scalar($value)) {
            return;
        }

        if (is_array($value)) {
            self::assertSerializableArgs($value);
            return;
        }

        if ($value instanceof Closure) {
            throw new TaskException(sprintf('%s contains a Closure, which cannot be transferred as JSON', $path));
        }

        if ($value instanceof JsonSerializable) {
            self::assertSerializableValue($value->jsonSerialize(), $path);
            return;
        }

        if (is_object($value)) {
            throw new TaskException(sprintf('%s contains object %s, implement JsonSerializable to transfer it', $path, get_class($value)));
        }

        throw new TaskException(sprintf('%s contains unsupported type %s', $path, get_debug_type($value)));
    }
}
