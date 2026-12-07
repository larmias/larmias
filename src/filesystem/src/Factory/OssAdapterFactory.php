<?php

declare(strict_types=1);

namespace Larmias\FileSystem\Factory;

use Larmias\FileSystem\Adapter\OssAdapter;
use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use League\Flysystem\FilesystemAdapter;

class OssAdapterFactory implements AdapterFactoryInterface
{
    /**
     * @param array $options
     * @return FilesystemAdapter
     */
    public function make(array $options): FilesystemAdapter
    {
        return new OssAdapter($options);
    }
}