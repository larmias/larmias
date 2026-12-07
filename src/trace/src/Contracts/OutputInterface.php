<?php

declare(strict_types=1);

namespace Larmias\Trace\Contracts;

interface OutputInterface
{
    /**
     * @param array $data
     * @return void
     */
    public function output(array $data): void;
}