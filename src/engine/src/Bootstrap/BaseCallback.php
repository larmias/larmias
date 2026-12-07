<?php

declare(strict_types=1);

namespace Larmias\Engine\Bootstrap;

use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Support\Helper;
use Larmias\Support\System;

class BaseCallback
{
    /**
     * @param object $object
     * @return void
     */
    public function setProcessTitle(object $object): void
    {
        $title = [];
        $kernelSettings = [];
        $config = [
            'type' => '',
            'name' => '',
            'workerId' => '',
        ];
        if ($object instanceof KernelInterface) {
            $config['type'] = 'Master';
        } else if ($object instanceof WorkerInterface) {
            $kernelSettings = $object->getKernel()->getConfig()->getSettings();
            $config['type'] = 'Worker';
            $config['name'] = $object->getName();
            $config['workerId'] = $object->getWorkerId();
        }
        $dot = $kernelSettings['process_title_dot'] ?? '.';
        $appName = $this->getAppName($kernelSettings);
        $title[] = $appName;
        $title[] = $config['type'];
        $title[] = $config['name'];
        $title[] = $config['workerId'];
        $title = implode($dot, array_filter($title, fn($value) => $value !== ''));
        if (isset($kernelSettings['process_title']) && is_callable($kernelSettings['process_title'])) {
            call_user_func($kernelSettings['process_title'], $object, $config);
        } else if (!empty($title)) {
            System::setProcessTitle($title);
        }
    }

    /**
     * @param array $kernelSettings
     * @return string
     */
    public function getAppName(array $kernelSettings): string
    {
        $appName = $kernelSettings['app_name'] ?? '';
        if (empty($appName)) {
            $appName = pathinfo(Helper::getStartFile())['filename'] ?? '';
        }

        return $appName;
    }
}