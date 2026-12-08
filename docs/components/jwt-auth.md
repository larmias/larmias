# JWT 认证

`jwt-auth` 提供访问令牌、刷新令牌、签名校验、过期校验和黑名单能力。访问令牌与刷新令牌会通过内置 `token_type` 声明区分，解析时会严格校验类型，避免刷新令牌被当作访问令牌使用，或访问令牌被当作刷新令牌使用。

## 安装

```bash
composer require larmias/jwt-auth
```

发布或创建配置文件 `config/jwt.php`，默认配置位于 `src/jwt-auth/publish/jwt.php`。

## 配置

```php
<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    // 登录方式：sso 为单点登录，mpop 为多点登录
    'login_type' => env('JWT_LOGIN_TYPE', 'mpop'),

    // 对称算法密钥。生产环境必须使用随机强密钥，不要使用示例值。
    'secret' => env('JWT_SECRET'),

    // JWT_SECRET 是否为 base64 编码后的密钥
    'secret_base64_encoded' => env('JWT_SECRET_BASE64_ENCODED', false),

    // 非对称算法使用的密钥文件，建议使用 file:// 路径
    'keys' => [
        'public' => env('JWT_PUBLIC_KEY'),
        'private' => env('JWT_PRIVATE_KEY'),
    ],

    // 访问令牌有效期，单位：秒
    'ttl' => env('JWT_TTL', 3600),

    // 刷新令牌有效期，单位：秒
    'refresh_ttl' => env('JWT_REFRESH_TTL', 7200),

    // 校验 iat/nbf/exp 时允许的时钟偏移，单位：秒
    'leeway' => env('JWT_LEEWAY', 0),

    // 签名算法
    'alg' => env('JWT_ALG', 'HS256'),

    'supported_algs' => [
        'HS256' => 'Lcobucci\JWT\Signer\Hmac\Sha256',
        'HS384' => 'Lcobucci\JWT\Signer\Hmac\Sha384',
        'HS512' => 'Lcobucci\JWT\Signer\Hmac\Sha512',
        'ES256' => 'Lcobucci\JWT\Signer\Ecdsa\Sha256',
        'ES384' => 'Lcobucci\JWT\Signer\Ecdsa\Sha384',
        'ES512' => 'Lcobucci\JWT\Signer\Ecdsa\Sha512',
        'RS256' => 'Lcobucci\JWT\Signer\Rsa\Sha256',
        'RS384' => 'Lcobucci\JWT\Signer\Rsa\Sha384',
        'RS512' => 'Lcobucci\JWT\Signer\Rsa\Sha512',
    ],

    'symmetry_algs' => ['HS256', 'HS384', 'HS512'],
    'asymmetric_algs' => ['RS256', 'RS384', 'RS512', 'ES256', 'ES384', 'ES512'],

    // 是否启用黑名单。登出、刷新后废弃旧 token 时建议开启。
    'blacklist_enabled' => env('JWT_BLACKLIST_ENABLED', true),

    // 黑名单缓存时间，单位：秒。实际缓存时间会取 max(blacklist_ttl, token 剩余有效期)。
    'blacklist_ttl' => env('JWT_BLACKLIST_CACHE_TTL', 86400),

    'blacklist_prefix' => 'larmias_jwt',

    // 多场景配置。场景配置会覆盖根配置。
    'scene' => [
        'default' => [],
    ],
];
```

::: warning 关于 `login_type`
发布模板里带有 `login_type`（sso / mpop）字段，但当前源码并未读取它。单点登录/多点登录的失效控制实际通过**黑名单**实现（登出或刷新时把旧 token 加入黑名单）。不要仅依赖 `login_type` 实现登录策略。
:::

关键配置说明：

| 配置 | 说明 |
| --- | --- |
| `secret` | HMAC 算法使用的密钥。为空时会拒绝生成或解析 token。 |
| `secret_base64_encoded` | `true` 时使用 `InMemory::base64Encoded()` 加载 `secret`。 |
| `keys.public` / `keys.private` | RSA/ECDSA 算法使用的公钥和私钥路径。缺失时会抛出异常。 |
| `ttl` / `refresh_ttl` | 访问令牌和刷新令牌有效期，单位为秒。 |
| `leeway` | 时钟偏移容忍时间，只用于时间声明校验，不应设置为 token 有效期。 |
| `blacklist_enabled` | 解析 token 时是否检查黑名单。 |
| `blacklist_ttl` | 黑名单最短缓存时间。token 未过期时会至少缓存到 token 过期。 |

## 基本使用

建议通过接口获取 JWT 实例：

```php
use Larmias\JWTAuth\Contracts\JWTInterface;

/** @var JWTInterface $jwt */
$jwt = $container->get(JWTInterface::class);
```

### 生成访问令牌

```php
$token = $jwt->buildAccessToken((string)$user->id, [
    'name' => $user->name,
    'email' => $user->email,
]);

$accessToken = $token->toString();
```

访问令牌会写入这些内置声明：

| 声明 | 说明 |
| --- | --- |
| `sub` | 调用 `buildAccessToken()` 传入的用户标识。 |
| `jti` | 随机生成的 token ID。 |
| `token_type` | 固定为 `access`。 |
| `iat` / `exp` | 签发时间（由 `JwtFacade::issue` 自动写入）与过期时间。组件不写入 `nbf`。 |

### 生成刷新令牌

```php
$token = $jwt->buildRefreshToken((string)$user->id);

$refreshToken = $token->toString();
```

刷新令牌的 `token_type` 固定为 `refresh`，有效期使用 `refresh_ttl`。

### 解析访问令牌

```php
use Larmias\JWTAuth\Exceptions\TokenBlacklistException;
use Larmias\JWTAuth\Exceptions\TokenExpiredException;
use Larmias\JWTAuth\Exceptions\TokenValidException;

try {
    $token = $jwt->parseAccessToken($accessToken);

    $userId = $token->claims()->get('sub');
    $email = $token->claims()->get('email');
} catch (TokenExpiredException) {
    // token 已过期
} catch (TokenBlacklistException) {
    // token 已加入黑名单
} catch (TokenValidException) {
    // token 格式、签名或类型不正确
}
```

`parseAccessToken()` 只接受 `token_type=access` 的令牌。如果传入刷新令牌，会抛出 `TokenValidException`。

### 解析刷新令牌

```php
try {
    $token = $jwt->parseRefreshToken($refreshToken);

    $userId = $token->claims()->get('sub');
} catch (TokenExpiredException) {
    // refresh token 已过期
} catch (TokenValidException) {
    // 不是合法 refresh token
}
```

`parseRefreshToken()` 只接受 `token_type=refresh` 的令牌。

## 自定义声明

可以通过数组添加业务声明：

```php
$token = $jwt->buildAccessToken((string)$user->id, [
    'name' => $user->name,
    'roles' => ['admin'],
]);
```

也可以通过闭包操作 `Lcobucci\JWT\Token\Builder`：

```php
use Lcobucci\JWT\Token\Builder;

$token = $jwt->buildAccessToken((string)$user->id, function (Builder $builder): Builder {
    return $builder
        ->withClaim('scope', ['order.read', 'order.write'])
        ->withClaim('tenant_id', 'tenant-1');
});
```

安全规则：

- 不要把敏感明文信息放入 JWT。JWT 默认只是签名，不是加密。
- 自定义 claim 不能覆盖最终的 `sub`、`jti`、`token_type`、`exp`。组件会在应用自定义声明后重新写入这些安全关键字段。
- `token_type` 是组件保留字段，不要作为业务字段使用。
- `lcobucci/jwt` 也会阻止通过 `withClaim()` 写入标准注册声明，例如 `iss`、`aud`、`sub`、`exp`、`nbf`、`iat`、`jti`。

## 黑名单

黑名单依赖 `Psr\SimpleCache\CacheInterface`。当 `blacklist_enabled=true` 时，解析 token 会检查黑名单。

### 加入黑名单

```php
$token = $jwt->parseAccessToken($accessToken);

$jwt->addBlackList($token);
```

黑名单缓存 key 使用 `blacklist_prefix` 和 token 字符串的 SHA-256 哈希生成，不直接使用原始 token。缓存时间会根据 token 剩余有效期和 `blacklist_ttl` 计算。

### 判断与移除

```php
if ($jwt->hasBlackList($token)) {
    // token 已失效
}

$jwt->removeBlackList($token);
```

登出、刷新令牌后废弃旧访问令牌、单点登录挤下线等场景都可以使用黑名单让旧 token 立即失效。

## 从请求中解析 Token

默认注册的 `ParserInterface` 实现是 `AuthHeaderParser`，会从 `Authorization` 请求头读取 Bearer token。

```http
Authorization: Bearer eyJ0eXAiOiJKV1QiLCJhbGciOi...
```

解析规则要求 `Bearer` 后必须有空白字符，`Bearertoken` 这类格式不会被接受：

```php
use Larmias\JWTAuth\Contracts\ParserInterface;

$tokenString = $container->get(ParserInterface::class)->parse();
```

`RequestParser` 还支持读取 `token` 请求头；查询参数 `?token=` 默认不会被读取，只有请求属性 `jwt_allow_query_token` 为 `true` 时才允许：

```php
$request = $request->withAttribute('jwt_allow_query_token', true);
```

不建议在普通接口中通过查询参数传递 token，因为它容易进入日志、浏览器历史和 Referer。

## 刷新 Token

常见刷新流程：

```php
$refreshToken = $jwt->parseRefreshToken($refreshTokenString);
$userId = $refreshToken->claims()->get('sub');

// 可选：将旧访问令牌加入黑名单
$oldAccessToken = $jwt->parseAccessToken($oldAccessTokenString);
$jwt->addBlackList($oldAccessToken);

$newAccessToken = $jwt->buildAccessToken($userId, [
    'name' => $user->name,
]);
```

如果刷新令牌也采用一次性使用策略，可以在解析成功后把旧刷新令牌加入黑名单，再签发新的刷新令牌。

## 多场景配置

可以为不同应用或业务场景配置不同密钥、有效期或算法：

```php
'scene' => [
    'default' => [],
    'admin' => [
        'ttl' => 1800,
        'refresh_ttl' => 3600,
        'secret' => env('JWT_ADMIN_SECRET'),
    ],
],
```

使用时切换场景：

```php
$adminJwt = $jwt->setScene('admin');

$token = $adminJwt->buildAccessToken((string)$admin->id);
```

也可以通过 `JWTFactoryInterface` 获取指定场景实例：

```php
use Larmias\JWTAuth\Contracts\JWTFactoryInterface;

$jwt = $container->get(JWTFactoryInterface::class)->get('admin');
```

## 算法选择

### HMAC

HMAC 使用同一个 `secret` 签名和验签：

```php
'alg' => 'HS256',
'secret' => env('JWT_SECRET'),
```

生产环境的 `JWT_SECRET` 应该足够长且随机。如果配置为空，组件会抛出 `JWT secret is required`。

### RSA / ECDSA

非对称算法使用私钥签名、公钥验签：

```php
'alg' => 'RS256',
'keys' => [
    'private' => 'file:///path/to/private.key',
    'public' => 'file:///path/to/public.key',
],
```

支持的非对称算法包括 `RS256`、`RS384`、`RS512`、`ES256`、`ES384`、`ES512`。

## 异常

| 异常 | 场景 |
| --- | --- |
| `TokenExpiredException` | token 已过期。 |
| `TokenValidException` | token 结构错误、签名不匹配、类型不匹配或其他校验失败。 |
| `TokenBlacklistException` | token 已加入黑名单。 |
| `RuntimeException` | 配置错误，例如密钥缺失或算法不支持。 |

## 登录与登出示例

### 登录

```php
$accessToken = $jwt->buildAccessToken((string)$user->id, [
    'name' => $user->name,
    'email' => $user->email,
]);

$refreshToken = $jwt->buildRefreshToken((string)$user->id);

return [
    'access_token' => $accessToken->toString(),
    'refresh_token' => $refreshToken->toString(),
    'token_type' => 'Bearer',
    'expires_in' => $jwt->getConfig('ttl', 3600),
];
```

### 登出

```php
$token = $jwt->parseAccessToken($accessToken);
$jwt->addBlackList($token);
```

### 中间件中校验

```php
use Larmias\JWTAuth\Contracts\JWTInterface;
use Larmias\JWTAuth\Contracts\ParserInterface;
use Larmias\JWTAuth\Exceptions\JWTException;

class JWTMiddleware
{
    public function __construct(
        protected JWTInterface $jwt,
        protected ParserInterface $parser,
    ) {
    }

    public function process($request, $handler)
    {
        try {
            $tokenString = $this->parser->parse();
            $token = $this->jwt->parseAccessToken($tokenString);

            return $handler->handle($request->withAttribute('jwt_token', $token));
        } catch (JWTException) {
            // 返回 401 响应
        }
    }
}
```
