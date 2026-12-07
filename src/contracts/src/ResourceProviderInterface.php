<?php

declare(strict_types=1);

namespace Larmias\Contracts;

interface ResourceProviderInterface
{
    /**
     * 导出资源句柄
     * @return mixed
     */
    public function exportResource(): mixed;
}