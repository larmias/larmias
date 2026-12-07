<?php

declare(strict_types=1);

namespace Larmias\Database;

use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @mixin DbIDE
 */
class Db extends AbstractFacade
{
    /**
     * @return string|object
     */
    public static function getFacadeAccessor(): string|object
    {
        return DbManagerInterface::class;
    }
}