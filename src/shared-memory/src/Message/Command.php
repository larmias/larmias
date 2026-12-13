<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Message;

use JsonException;
use Larmias\SharedMemory\Exceptions\CommandException;
use Stringable;
use function is_array;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;

/**
 * @phpstan-consistent-constructor
 */
class Command implements Stringable
{
    /**
     * @var string
     */
    public const COMMAND_PING = 'ping';

    /**
     * @var string
     */
    public const COMMAND_SELECT = 'select';

    /**
     * @var string
     */
    public const COMMAND_AUTH = 'auth';

    /**
     * @var string
     */
    public const COMMAND_STR = 'str';

    /**
     * @var string
     */
    public const COMMAND_CHANNEL = 'channel';

    /**
     * @var string
     */
    public const COMMAND_QUEUE = 'queue';

    /**
     * @param string $name
     * @param array $args
     * @param string|null $id
     */
    public function __construct(public string $name, public array $args = [], public ?string $id = null)
    {
    }

    /**
     * @param string $name
     * @param array $args
     * @param string|null $id
     * @return string
     */
    public static function build(string $name, array $args = [], ?string $id = null): string
    {
        $command = new static($name, $args, $id);

        return $command->toString();
    }

    /**
     * @param string $raw
     * @return Command
     * @throws CommandException
     */
    public static function parse(string $raw): Command
    {
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new CommandException('Invalid command payload: ' . $e->getMessage(), 0, $e);
        }

        $name = is_array($data) ? ($data['name'] ?? null) : null;
        $args = is_array($data) ? ($data['args'] ?? []) : null;
        $id = is_array($data) && isset($data['id']) && is_scalar($data['id']) ? (string)$data['id'] : null;
        if (!is_string($name) || $name === '' || !is_array($args)) {
            throw new CommandException('Invalid command payload: name and args are required');
        }

        return new static($name, $args, $id);
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        $result = [
            'name' => $this->name,
            'args' => $this->args,
        ];
        if ($this->id !== null) {
            $result['id'] = $this->id;
        }

        return $result;
    }

    /**
     * @return string
     */
    public function toString(): string
    {
        return (string)json_encode(
            $this->toArray(),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * @return string
     */
    public function __toString(): string
    {
        return $this->toString();
    }
}
