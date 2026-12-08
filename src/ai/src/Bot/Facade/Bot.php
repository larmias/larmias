<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Facade;

use Larmias\Ai\Bot\Contracts\BotClientInterface;
use Larmias\Ai\Bot\Contracts\BotManagerInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static BotClientInterface client(?string $name = null)
 * @method static BotClientInterface make(string $name, array $options = [])
 * @method static mixed getConfig(?string $key = null, mixed $default = null)
 */
class Bot extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return BotManagerInterface::class;
    }
}
