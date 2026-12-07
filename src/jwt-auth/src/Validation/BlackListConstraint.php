<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Validation;

use Larmias\JWTAuth\Contracts\BlacklistInterface;
use Larmias\JWTAuth\Exceptions\TokenBlacklistException;
use Lcobucci\JWT\Token;
use Lcobucci\JWT\Validation\Constraint;

class BlackListConstraint implements Constraint
{
    public function __construct(protected BlacklistInterface $blacklist, protected array $config = [])
    {
    }

    public function assert(Token $token): void
    {
        $enabled = filter_var($this->config['blacklist_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return;
        }

        if ($this->blacklist->has($token, $this->config)) {
            throw new TokenBlacklistException('The token is in blacklist.');
        }
    }
}
