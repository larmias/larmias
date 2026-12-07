<?php

declare(strict_types=1);

namespace Larmias\JWTAuth;

use Closure;
use Larmias\JWTAuth\Contracts\BlacklistInterface;
use Larmias\JWTAuth\Exceptions\TokenBlacklistException;
use Larmias\JWTAuth\Exceptions\TokenExpiredException;
use Larmias\JWTAuth\Exceptions\TokenValidException;
use Larmias\JWTAuth\Validation\AccessTokenConstraint;
use Larmias\JWTAuth\Validation\BlackListConstraint;
use Larmias\JWTAuth\Validation\RefreshTokenConstraint;
use Lcobucci\JWT\JwtFacade;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key;
use Lcobucci\JWT\Token\Builder;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Validation\Constraint;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Constraint\StrictValidAt;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Token\InvalidTokenStructure;
use Lcobucci\JWT\Exception as LcobucciJWTException;
use DateTimeImmutable;
use DateInterval;
use Psr\Clock\ClockInterface;
use RuntimeException;
use Throwable;

class JWT extends AbstractJWT
{
    protected BlacklistInterface $blackList;

    protected ClockInterface $clock;

    protected Constraint $accessTokenConstraint;

    protected Constraint $refreshTokenConstraint;

    /*
     * 初始化
     */
    public function initialize(
        BlacklistInterface     $blackList,
        Clock                  $clock,
        AccessTokenConstraint  $accessTokenConstraint,
        RefreshTokenConstraint $refreshTokenConstraint,
    ): void
    {
        $this->blackList = $blackList;
        $this->clock = $clock;
        $this->accessTokenConstraint = $accessTokenConstraint;
        $this->refreshTokenConstraint = $refreshTokenConstraint;
    }

    /**
     * 构建授权访问TOKEN
     * @param string $identifier
     * @param array|Closure $claims
     * @return UnencryptedToken
     */
    public function buildAccessToken(string $identifier, array|Closure $claims = []): UnencryptedToken
    {
        return $this->buildToken($identifier, $claims);
    }

    /**
     * 构建刷新授权访问token
     * @param string $identifier
     * @param array|Closure $claims
     * @return UnencryptedToken
     */
    public function buildRefreshToken(string $identifier, array|Closure $claims = []): UnencryptedToken
    {
        return $this->buildToken($identifier, $claims, 2);
    }

    /**
     * 解析授权访问token
     * @param string $token
     * @return UnencryptedToken
     * @throws Throwable
     */
    public function parseAccessToken(string $token): UnencryptedToken
    {
        return $this->parseToken($token);
    }

    /**
     * 解析刷新授权访问token
     * @param string $token
     * @return UnencryptedToken
     * @throws Throwable
     */
    public function parseRefreshToken(string $token): UnencryptedToken
    {
        return $this->parseToken($token, 2);
    }

    /**
     * 拉黑token
     * @param UnencryptedToken $token
     * @return bool
     */
    public function addBlackList(UnencryptedToken $token): bool
    {
        return $this->blackList->add($token, $this->getConfig());
    }

    /**
     * 该token是否被拉黑
     * @param UnencryptedToken $token
     * @return bool
     */
    public function hasBlackList(UnencryptedToken $token): bool
    {
        return $this->blackList->has($token, $this->getConfig());
    }

    /**
     * 移除token黑名单
     * @param UnencryptedToken $token
     * @return bool
     */
    public function removeBlackList(UnencryptedToken $token): bool
    {
        return $this->blackList->remove($token, $this->getConfig());
    }

    /**
     * @throws Throwable
     */
    protected function parseToken(string $token, int $type = 1): UnencryptedToken
    {
        try {
            return $this->getJwtFacade()
                ->parse($token,
                    new SignedWith($this->getSigner(), $this->getSigningKey('public')),
                    new StrictValidAt($this->clock, $this->getLeeway()),
                    new BlackListConstraint($this->blackList, $this->getConfig()),
                    $type == 1 ? $this->accessTokenConstraint : $this->refreshTokenConstraint
                );
        } catch (Throwable $e) {
            if ($e instanceof RequiredConstraintsViolated) {
                if (str_contains($e->getMessage(), 'is expired')) {
                    throw new TokenExpiredException('The token is expired');
                }

                if (str_contains($e->getMessage(), 'signature mismatch')) {
                    throw new TokenValidException('Token signature mismatch');
                }

                if (str_contains($e->getMessage(), 'Token is a refresh token')) {
                    throw new TokenValidException('Token is a refresh token');
                }

                if (str_contains($e->getMessage(), 'Token is not an access token')) {
                    throw new TokenValidException('Token is not an access token');
                }

                if (str_contains($e->getMessage(), 'Token is not a refresh token')) {
                    throw new TokenValidException('Token is not a refresh token');
                }

                if (str_contains($e->getMessage(), 'The token is in blacklist')) {
                    throw new TokenBlacklistException('The token is in blacklist');
                }
            }

            if ($e instanceof InvalidTokenStructure) {
                throw new TokenValidException($e->getMessage());
            }

            if ($e instanceof LcobucciJWTException) {
                throw new TokenValidException($e->getMessage());
            }

            throw $e;
        }
    }

    protected function getJwtFacade(): JwtFacade
    {
        return new JwtFacade(clock: $this->clock);
    }

    /**
     * 构建Token
     * @param string $identifier
     * @param array|Closure $claims
     * @param int $type
     * @return UnencryptedToken
     */
    protected function buildToken(string $identifier, array|Closure $claims = [], int $type = 1): UnencryptedToken
    {
        return $this->getJwtFacade()->issue($this->getSigner(), $this->getSigningKey(),
            function (Builder $builder, DateTimeImmutable $immutable) use ($identifier, $claims, $type) {
                if ($claims instanceof Closure) {
                    $builder = $claims($builder);
                } else {
                    foreach ($claims as $key => $value) {
                        $builder = $builder->withClaim($key, $value);
                    }
                }

                return $builder->relatedTo($identifier)
                    ->identifiedBy($this->generateTokenId())
                    ->withClaim('token_type', $type == 1 ? 'access' : 'refresh')
                    ->expiresAt($type == 1 ? $this->getExpireAt($immutable) : $this->getRefreshExpireAt($immutable));
            });
    }

    protected function getSigner(): Signer
    {
        $config = $this->getConfig();
        if (!isset($config['supported_algs'][$config['alg']])) {
            throw new RuntimeException('Unsupported alg');
        }

        return new $config['supported_algs'][$config['alg']];
    }

    /**
     * @param string $type
     * @return Key
     */
    protected function getSigningKey(string $type = 'private'): Key
    {
        $config = $this->getConfig();

        // 对称算法
        if (in_array($config['alg'], $config['symmetry_algs'], true)) {
            $secret = (string)($config['secret'] ?? '');
            if ($secret === '') {
                throw new RuntimeException('JWT secret is required');
            }

            $key = $this->getConfigBool('secret_base64_encoded')
                ? InMemory::base64Encoded($secret)
                : InMemory::plainText($secret);
        }

        // 非对称
        if (in_array($config['alg'], $config['asymmetric_algs'], true)) {
            if (empty($config['keys'][$type])) {
                throw new RuntimeException(sprintf('JWT %s key is required', $type));
            }

            $key = InMemory::file($config['keys'][$type]);
        }

        if (!isset($key)) {
            throw new RuntimeException('Unsupported alg');
        }

        return $key;
    }

    protected function getExpireAt(DateTimeImmutable $immutable): DateTimeImmutable
    {
        return $immutable->modify(sprintf('%+d second', (int)$this->getConfig('ttl', 3600)));
    }

    protected function getRefreshExpireAt(DateTimeImmutable $immutable): DateTimeImmutable
    {
        return $immutable->modify(sprintf('%+d second', (int)$this->getConfig('refresh_ttl', 7200)));
    }

    protected function getLeeway(): DateInterval
    {
        return new DateInterval(sprintf('PT%sS', max(0, (int)$this->getConfig('leeway', 0))));
    }

    protected function generateTokenId(): string
    {
        return bin2hex(random_bytes(16));
    }

    protected function getConfigBool(string $key, bool $default = false): bool
    {
        return filter_var($this->getConfig($key, $default), FILTER_VALIDATE_BOOLEAN);
    }
}
