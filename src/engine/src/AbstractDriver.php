<?php

declare(strict_types=1);

namespace Larmias\Engine;

use Larmias\Engine\Contracts\DriverInterface;
use function Larmias\Collection\data_get;

abstract class AbstractDriver implements DriverInterface
{
    protected array $settings = [];

    /**
     * @param string $name
     * @param mixed|null $default
     * @return mixed
     */
    public function getSettings(string $name, mixed $default = null): mixed
    {
        return data_get($this->settings, $name, $default);
    }

    /**
     * @param array $settings
     * @return void
     */
    public function setSettings(array $settings = []): void
    {
        $this->settings = array_merge($this->settings, $settings);
    }
}