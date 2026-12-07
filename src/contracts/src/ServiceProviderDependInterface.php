<?php

declare(strict_types=1);

namespace Larmias\Contracts;

interface ServiceProviderDependInterface
{
    /**
     * @return array
     */
    public function depend(): array;
}