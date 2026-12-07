<?php

declare(strict_types=1);

namespace Larmias\Validation\Contracts;

interface ValidatesWhenResolved
{
    public function validateResolved(): void;
}