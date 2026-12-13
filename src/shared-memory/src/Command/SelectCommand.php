<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Command;

use Larmias\SharedMemory\Context;
use Larmias\SharedMemory\Exceptions\CommandException;
use function is_scalar;
use function preg_match;
use function strlen;

class SelectCommand extends Command
{
    /**
     * @var int
     */
    public const MAX_SELECT_LENGTH = 64;

    /**
     * @return string
     */
    public function handle(): string
    {
        $select = $this->command->args[0] ?? 'default';
        if (!is_scalar($select)) {
            throw new CommandException('Invalid store select');
        }

        $select = (string)$select;
        if ($select === '' || strlen($select) > self::MAX_SELECT_LENGTH || !preg_match('/^[A-Za-z0-9_-]+$/', $select)) {
            throw new CommandException('Invalid store select, only letters, digits, "_" and "-" are allowed');
        }

        Context::setStoreSelect($select);
        return 'ok';
    }
}