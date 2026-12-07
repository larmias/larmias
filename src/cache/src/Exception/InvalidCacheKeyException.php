<?php

declare(strict_types=1);

namespace Larmias\Cache\Exception;

use InvalidArgumentException;
use Psr\SimpleCache\InvalidArgumentException as PsrInvalidArgumentException;

class InvalidCacheKeyException extends InvalidArgumentException implements PsrInvalidArgumentException
{
}
