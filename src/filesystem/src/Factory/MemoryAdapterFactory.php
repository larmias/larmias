<?php

declare(strict_types=1);

namespace Larmias\FileSystem\Factory;

use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;

class MemoryAdapterFactory implements AdapterFactoryInterface
{
    /**
     * @param array $options
     * @return FilesystemAdapter
     */
    public function make(array $options): FilesystemAdapter
    {
        return new InMemoryFilesystemAdapter();
    }
}