<?php

declare(strict_types=1);

namespace Larmias\Log\Facade;

use Larmias\Facade\AbstractFacade;
use Larmias\Log\Channel;
use Larmias\Log\LoggerManager;
use Stringable;

/**
 * @method static void emergency(string|Stringable $message, array $context = [])
 * @method static void alert(string|Stringable $message, array $context = [])
 * @method static void critical(string|Stringable $message, array $context = [])
 * @method static void error(string|Stringable $message, array $context = [])
 * @method static void warning(string|Stringable $message, array $context = [])
 * @method static void notice(string|Stringable $message, array $context = [])
 * @method static void info(string|Stringable $message, array $context = [])
 * @method static void debug(string|Stringable $message, array $context = [])
 * @method static void sql(string|Stringable $message, array $context = [])
 * @method static void log(string $level, string|Stringable $message, array $context = [])
 * @method static void write(string|Stringable $message, string $level, array $context = [])
 * @method static void record(string|Stringable $message, string $level, array $context = [])
 * @method static void save(string|null $name = null)
 * @method static Channel channel(string|null $name = null)
 * @method static mixed getConfig(string|null $name = null, mixed $default = null)
 */
class Logger extends AbstractFacade
{
    /**
     * @return string|object
     */
    public static function getFacadeAccessor(): string|object
    {
        return LoggerManager::class;
    }
}