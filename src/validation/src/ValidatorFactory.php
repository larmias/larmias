<?php

declare(strict_types=1);

namespace Larmias\Validation;

use Larmias\Contracts\Validator\ValidatorFactoryInterface;
use Larmias\Contracts\ValidatorInterface;

class ValidatorFactory implements ValidatorFactoryInterface
{
    public function make(array $data = [], array $rules = [], array $messages = [], array $attributes = []): ValidatorInterface
    {
        return Validator::make($data, $rules, $messages, $attributes);
    }
}