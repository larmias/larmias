<?php

declare(strict_types=1);

namespace Larmias\Contracts\Validator;

use Larmias\Contracts\ValidatorInterface;

interface ValidatorFactoryInterface
{
    public function make(array $data = [], array $rules = [], array $messages = [], array $attributes = []): ValidatorInterface;
}