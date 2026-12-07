<?php

declare(strict_types=1);

namespace Larmias\Stringable;

/**
 * @param string $buffer
 * @return StringBuffer
 */
function str_buffer(string $buffer): StringBuffer
{
    return new StringBuffer($buffer);
}