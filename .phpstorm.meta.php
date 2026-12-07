<?php

declare(strict_types=1);

use Larmias\Contracts\ContainerInterface;

use function Larmias\Support\make;

// Reflect
override(ContainerInterface::make(0), map(['' => '@']));
override(ContainerInterface::get(0), map(['' => '@']));
override(make(0), map(['' => '@']));