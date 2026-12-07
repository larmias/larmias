<?php

declare(strict_types=1);

namespace Larmias\Framework\Annotation;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class AnnotationHandler
{
    /**
     * @param string|array $annotations
     */
    public function __construct(public string|array $annotations = [])
    {
    }
}