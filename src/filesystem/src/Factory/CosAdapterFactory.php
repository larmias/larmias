<?php

declare(strict_types=1);

namespace Larmias\FileSystem\Factory;

use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use League\Flysystem\FilesystemAdapter;
use Overtrue\Flysystem\Cos\CosAdapter;

class CosAdapterFactory implements AdapterFactoryInterface
{
    public function make(array $options): FilesystemAdapter
    {
        return new CosAdapter($options);
    }
}
