<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Validation;

use Lcobucci\JWT\Token;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\ConstraintViolation;

class RefreshTokenConstraint implements Constraint
{
    public function assert(Token $token): void
    {
        if ($token->claims()->get('token_type', 'access') !== 'refresh') {
            throw ConstraintViolation::error('Token is not a refresh token', $this);
        }
    }
}
