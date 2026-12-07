<?php

declare(strict_types=1);

namespace Larmias\Contracts\Validator;

use Larmias\Contracts\ValidatorInterface;
use RuntimeException;
use function array_values;
use function implode;
use const PHP_EOL;

class ValidatorException extends RuntimeException
{
    public function __construct(protected ValidatorInterface $validator)
    {
        $values = array_values($this->validator->errors());
        parent::__construct(
            rtrim(implode(PHP_EOL, array_map(fn($item) => implode(PHP_EOL, $item), $values)), PHP_EOL)
        );
    }

    public function getErrors(): array
    {
        return $this->validator->errors();
    }

    public function getValidator(): ValidatorInterface
    {
        return $this->validator;
    }
}
