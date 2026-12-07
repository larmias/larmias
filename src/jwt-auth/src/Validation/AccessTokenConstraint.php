<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Validation;

use Lcobucci\JWT\Token;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;

class AccessTokenConstraint implements Constraint
{
    public function assert(Token $token): void
    {
        if ($token->claims()->get('token_type') !== 'access') {
            throw ConstraintViolation::error('Token is not an access token', $this);
        }
    }
}
