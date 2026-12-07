<?php

declare(strict_types=1);

namespace Larmias\FileSystem\Factory;

use Larmias\FileSystem\Contracts\AdapterFactoryInterface;
use League\Flysystem\FilesystemAdapter;
use Overtrue\Flysystem\Qiniu\QiniuAdapter;

class QiniuAdapterFactory implements AdapterFactoryInterface
{
    public function make(array $options): FilesystemAdapter
    {
        return new QiniuAdapter($options['accessKey'], $options['secretKey'], $options['bucket'], $options['domain']);
    }
}
