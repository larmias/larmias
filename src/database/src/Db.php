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
    public static function getFacadeAccessor(): object|string
    {
        return DbManagerInterface::class;
    }
}
