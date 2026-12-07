<?php

declare(strict_types=1);

namespace Larmias\Validation\Annotation;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class Scene
{
    public function __construct(public ?string $scene = null)
    {
    }
}