<?php

declare(strict_types=1);

namespace LarmiasTest\JWT;

use Larmias\Http\Message\ServerRequest;
use Larmias\JWTAuth\Contracts\JWTFactoryInterface;
use Larmias\JWTAuth\Contracts\JWTInterface;
use Larmias\JWTAuth\Exceptions\JWTException;
use Larmias\JWTAuth\Exceptions\TokenBlacklistException;
use Larmias\JWTAuth\Exceptions\TokenExpiredException;
use Larmias\JWTAuth\Exceptions\TokenValidException;
use Larmias\JWTAuth\Parser\AuthHeaderParser;
use Larmias\JWTAuth\Parser\RequestParser;
use Lcobucci\JWT\Encoding\ChainedFormatter;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Hmac\Sha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Token\Builder;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

#[Group('unit')]
class JWTAuthTest extends TestCase
{
    public function testBuildAccessTokenUsesSubjectAndUniqueTokenId(): void
    {
        $first = $this->getJWT()->buildAccessToken('user-1');
        $second = $this->getJWT()->buildAccessToken('user-1');

        $this->assertSame('user-1', $first->claims()->get('sub'));
        $this->assertSame('access', $first->claims()->get('token_type'));
        $this->assertNotSame('user-1', $first->claims()->get('jti'));
        $this->assertNotSame($first->claims()->get('jti'), $second->claims()->get('jti'));
    }

    public function testBuildRefreshTokenMarksRefreshTypeWithoutOverwritingSubject(): void
    {
        $token = $this->getJWT()->buildRefreshToken('user-1');

        $this->assertSame('user-1', $token->claims()->get('sub'));
        $this->assertSame('refresh', $token->claims()->get('token_type'));
    }

    public function testParseAccessTokenRejectsRefreshToken(): void
    {
        $token = $this->getJWT()->buildRefreshToken('user-1');

        $this->expectException(TokenValidException::class);
        $this->getJWT()->parseAccessToken($token->toString());
    }

    public function testParseRefreshTokenRejectsAccessToken(): void
    {
        $token = $this->getJWT()->buildAccessToken('user-1');

        $this->expectException(TokenValidException::class);
        $this->getJWT()->parseRefreshToken($token->toString());
    }

    public function testCustomClaimsCannotOverrideAccessTokenType(): void
    {
        $token = $this->getJWT()->buildAccessToken('user-1', ['token_type' => 'refresh']);

        $this->assertSame('access', $token->claims()->get('token_type'));

        $this->expectException(TokenValidException::class);
        $this->getJWT()->parseRefreshToken($token->toString());
    }

    public function testCustomClaimClosureCannotOverrideSecurityClaims(): void
    {
        $token = $this->getJWT()->buildRefreshToken('user-1', function (Builder $builder): Builder {
            return $builder
                ->relatedTo('attacker')
                ->withClaim('token_type', 'access')
                ->expiresAt(new \DateTimeImmutable('-1 day'));
        });

        $this->assertSame('user-1', $token->claims()->get('sub'));
        $this->assertSame('refresh', $token->claims()->get('token_type'));
        $this->assertGreaterThan(time(), $token->claims()->get('exp')->getTimestamp());
    }

    public function testAccessTokenRequiresExplicitTokenType(): void
    {
        $tokenString = Builder::new(new JoseEncoder(), ChainedFormatter::withUnixTimestampDates())
            ->relatedTo('user-1')
            ->identifiedBy('legacy-token')
            ->issuedAt(new \DateTimeImmutable())
            ->canOnlyBeUsedAfter(new \DateTimeImmutable())
            ->expiresAt(new \DateTimeImmutable('+1 hour'))
            ->getToken(new Sha256(), InMemory::plainText(str_repeat('a', 32)))
            ->toString();

        $this->expectException(TokenValidException::class);
        $this->expectExceptionMessage('Token is not an access token');
        $this->getJWT()->parseAccessToken($tokenString);
    }

    public function testExpiredTokenIsRejectedWithoutTtlSizedLeeway(): void
    {
        $this->getConfig()->set('jwt.ttl', -1);
        $token = $this->getJWT()->buildAccessToken('user-1');

        $this->expectException(TokenExpiredException::class);
        $this->getJWT()->parseAccessToken($token->toString());
    }

    public function testBlacklistedTokenIsRejected(): void
    {
        $token = $this->getJWT()->buildAccessToken('user-1');

        $this->assertTrue($this->getJWT()->addBlackList($token));

        $this->expectException(TokenBlacklistException::class);
        $this->getJWT()->parseAccessToken($token->toString());
    }

    public function testStringFalseDisablesBlacklist(): void
    {
        $this->getConfig()->set('jwt.blacklist_enabled', 'false');
        $token = $this->getJWT()->buildAccessToken('user-1');

        $this->assertTrue($this->getJWT()->addBlackList($token));
        $this->assertSame('user-1', $this->getJWT()->parseAccessToken($token->toString())->claims()->get('sub'));
    }

    public function testMissingSecretIsRejectedForSymmetricAlgorithms(): void
    {
        $this->getConfig()->set('jwt.secret', '');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JWT secret is required');
        $this->getJWT()->buildAccessToken('user-1');
    }

    public function testStringFalseDoesNotEnableBase64EncodedSecret(): void
    {
        $this->getConfig()->set('jwt.secret_base64_encoded', 'false');

        $token = $this->getJWT()->buildAccessToken('user-1');

        $this->assertSame('user-1', $this->getJWT()->parseAccessToken($token->toString())->claims()->get('sub'));
    }

    public function testUnsupportedAlgorithmIsRejectedClearly(): void
    {
        $this->getConfig()->set('jwt.alg', 'none');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported alg');
        $this->getJWT()->buildAccessToken('user-1');
    }

    public function testUnknownSceneIsRejectedClearly(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('JWT scene [missing] is not configured');
        $this->getJWT('missing')->buildAccessToken('user-1');
    }

    public function testInvalidPayloadIsConvertedToTokenValidException(): void
    {
        $token = $this->getJWT()->buildAccessToken('user-1');
        [$header, , $signature] = explode('.', $token->toString());
        $tokenString = $header . '.' . $this->base64UrlEncode('not-json') . '.' . $signature;

        $this->expectException(TokenValidException::class);
        $this->getJWT()->parseAccessToken($tokenString);
    }

    public function testAuthHeaderParserRequiresBearerPrefixAndWhitespace(): void
    {
        $this->setRequest($this->makeRequest(['authorization' => 'Bearer token-value']));

        $this->assertSame('token-value', $this->container->get(AuthHeaderParser::class)->parse());

        $this->setRequest($this->makeRequest(['authorization' => 'Bearertoken-value']));

        $this->assertSame('', $this->container->get(AuthHeaderParser::class)->parse());
    }

    public function testRequestParserDoesNotReadQueryTokenByDefault(): void
    {
        $this->setRequest($this->makeRequest(query: ['token' => 'query-token']));

        $this->assertSame('', $this->container->get(RequestParser::class)->parse());
    }

    public function testRequestParserCanReadQueryTokenWhenExplicitlyAllowed(): void
    {
        $this->setRequest($this->makeRequest(query: ['token' => 'query-token'])
            ->withAttribute('jwt_allow_query_token', true));

        $this->assertSame('query-token', $this->container->get(RequestParser::class)->parse());
    }

    public function testRequestParserRejectsArrayAndEmptyQueryToken(): void
    {
        $parser = $this->container->get(RequestParser::class);

        $this->setRequest($this->makeRequest(query: ['token' => ['x']])
            ->withAttribute('jwt_allow_query_token', true));
        $this->assertSame('', $parser->parse());

        $this->setRequest($this->makeRequest(query: ['token' => ''])
            ->withAttribute('jwt_allow_query_token', true));
        $this->assertSame('', $parser->parse());
    }

    public function testSceneSwitchReturnsIsolatedInstance(): void
    {
        $shared = $this->container->get(JWTInterface::class);
        $api = $shared->setScene('api');

        $this->assertNotSame($shared, $api);
        $this->assertSame('default', $shared->getScene());
        $this->assertSame('api', $api->getScene());
    }

    public function testFactoryReturnsIndependentSceneInstances(): void
    {
        $this->getConfig()->set('jwt.scene.api', ['ttl' => 60]);
        $factory = $this->container->get(JWTFactoryInterface::class);

        $first = $factory->get('api');
        $second = $factory->get('api');
        $this->assertNotSame($first, $second);

        $first->setScene('default');
        $this->assertSame('api', $second->getScene());
        $this->assertSame('api', $factory->get('api')->getScene());
    }

    public function testBlackListCanBeAddedAndRemoved(): void
    {
        $jwt = $this->getJWT();
        $token = $jwt->buildAccessToken('user-1');

        $this->assertTrue($jwt->addBlackList($token));
        $this->assertTrue($jwt->hasBlackList($token));
        $this->assertTrue($jwt->removeBlackList($token));
        $this->assertFalse($jwt->hasBlackList($token));
    }

    public function testSceneConfigOverridesDefaults(): void
    {
        $this->getConfig()->set('jwt.scene.api', ['ttl' => 60]);
        $jwt = $this->getJWT('api');

        $this->assertSame('api', $jwt->getScene());
        $this->assertSame(60, $jwt->getConfig('ttl'));
        $this->assertSame('fallback', $jwt->getConfig('missing', 'fallback'));
    }

    private function makeRequest(array $headers = [], array $query = []): ServerRequestInterface
    {
        return ServerRequest::create([
            'method' => 'GET',
            'uri' => '/',
            'header' => $headers,
            'rawBody' => '',
            'protocolVersion' => '1.1',
            'query' => $query,
        ]);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
