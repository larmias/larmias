<?php

declare(strict_types=1);

namespace Larmias\VarDumper\Contracts;

interface DumperInterface
{
    /**
     * @param array $vars
     * @return string
     */
    public function format(array $vars): string;
}