# JWT 认证

`larmias/jwt-auth` 提供访问令牌、刷新令牌、签名与过期校验、黑名单能力。访问令牌与刷新令牌通过内置的 `token_type` 声明区分，解析时严格校验类型，避免混用。

## 安装与服务注册

```bash
composer require larmias/jwt-auth
```

`JWTAuthServiceProvider` 用 `bindIf` 注册以下接口（可提前绑定覆盖）：

| 接口 | 默认实现 |
| --- | --- |
| `JWTInterface` | `JWT` |
| `JWTFactoryInterface` | `JWTFactory` |
| `BlacklistInterface` | `BlackList` |
| `ParserInterface` | `AuthHeaderParser` |

::: warning 需手动注册服务提供者
子包 `composer.json` 的 `extra.larmias.providers` 为**空数组**，不会自动注册。需在应用的 `config/app.php` 的 `providers` 中显式加入 `Larmias\JWTAuth\Providers\JWTAuthServiceProvider::class`，否则容器无法解析上述接口。
:::

发布配置到 `config/jwt.php`：

```php
php bin/larmias vendor:publish -p "Larmias\JWTAuth\Providers\JWTAuthServiceProvider"
```

## 配置

```php
use function Larmias\Support\env;

return [
    'login_type' => env('JWT_LOGIN_TYPE', 'mpop'),       // 见下方说明
    'secret' => env('JWT_SECRET'),                       // HMAC 密钥
    'secret_base64_encoded' => env('JWT_SECRET_BASE64_ENCODED', false),
    'keys' => [
        'public' => env('JWT_PUBLIC_KEY'),               // 非对称公钥，建议 file:// 路径
        'private' => env('JWT_PRIVATE_KEY'),             // 非对称私钥
    ],
    'ttl' => env('JWT_TTL', 3600),                       // 访问令牌有效期（秒）
    'refresh_ttl' => env('JWT_REFRESH_TTL', 7200),       // 刷新令牌有效期（秒）
    'leeway' => env('JWT_LEEWAY', 0),                    // 时间声明校验的时钟偏移（秒）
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
    'blacklist_enabled' => env('JWT_BLACKLIST_ENABLED', true),
    'blacklist_ttl' => env('JWT_BLACKLIST_CACHE_TTL', 86400),
    'blacklist_prefix' => 'larmias_jwt',
    'scene' => [
        'default' => [],
    ],
];
```

::: warning 关于 `login_type`
模板带 `login_type`（sso / mpop），但**当前源码未读取它**。单点/多点登录的失效控制实际通过黑名单实现（登出或刷新时拉黑旧 token），不要仅依赖 `login_type`。
:::

| 配置 | 说明 |
| --- | --- |
| `secret` | HMAC 密钥，为空时生成 / 解析抛 `JWT secret is required`。 |
| `secret_base64_encoded` | `true` 时按 base64 解码密钥；字符串 `'false'` 等同 `false`。 |
| `keys.public` / `keys.private` | RSA / ECDSA 的公钥与私钥路径，缺失抛 `JWT {type} key is required`。 |
| `ttl` / `refresh_ttl` | 访问 / 刷新令牌有效期（秒）。 |
| `leeway` | 时间声明校验的时钟偏移，只用于 `iat` / `nbf` / `exp`，不设为 token 有效期。 |
| `blacklist_enabled` | 解析时是否检查黑名单；字符串 `'false'` 可关闭。 |
| `blacklist_ttl` | 黑名单最短缓存秒数，实际取 `max(blacklist_ttl, token 剩余有效期)`，token 已过期时为 1 秒。 |
| `scene` | 场景配置，会覆盖同名根配置。 |

## 获取 JWT 实例

```php
use Larmias\JWTAuth\Contracts\JWTInterface;

/** @var JWTInterface $jwt */
$jwt = $container->get(JWTInterface::class);
```

## 生成令牌

```php
// 访问令牌
$token = $jwt->buildAccessToken((string)$user->id, [
    'name' => $user->name,
    'email' => $user->email,
]);
$accessToken = $token->toString();

// 刷新令牌
$refreshToken = $jwt->buildRefreshToken((string)$user->id)->toString();
```

内置声明：

| 声明 | 说明 |
| --- | --- |
| `sub` | 传入的用户标识。 |
| `jti` | 随机 token ID（`bin2hex(random_bytes(16))`）。 |
| `token_type` | 访问令牌为 `access`，刷新令牌为 `refresh`。 |
| `iat` / `exp` | 签发时间与过期时间；组件不写 `nbf`。 |

刷新令牌的 `token_type` 固定为 `refresh`，有效期用 `refresh_ttl`。

## 解析令牌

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
    // 结构、签名或类型校验失败
}
```

`parseAccessToken()` 只接受 `token_type=access` 的令牌，`parseRefreshToken()` 只接受 `token_type=refresh`。传入另一类型会抛 `TokenValidException`。刷新令牌解析：

```php
try {
    $token = $jwt->parseRefreshToken($refreshToken);
    $userId = $token->claims()->get('sub');
} catch (TokenExpiredException | TokenValidException $e) {
    // 过期或非法
}
```

## 自定义声明

`buildAccessToken()` / `buildRefreshToken()` 的第二参数支持数组或闭包：

```php
// 数组
$token = $jwt->buildAccessToken((string)$user->id, [
    'name' => $user->name,
    'roles' => ['admin'],
]);

// 闭包：操作 Lcobucci\JWT\Token\Builder
use Lcobucci\JWT\Token\Builder;

$token = $jwt->buildAccessToken((string)$user->id, function (Builder $builder): Builder {
    return $builder
        ->withClaim('scope', ['order.read', 'order.write'])
        ->withClaim('tenant_id', 'tenant-1');
});
```

规则：

- JWT 只做签名不加密，不要放敏感明文。
- `sub`、`jti`、`token_type`、`exp` 会在自定义声明之后写入，无法被覆盖（闭包里改 `relatedTo()` / `expiresAt()` 也无效）。
- `lcobucci/jwt` 也会阻止用 `withClaim()` 写标准注册声明（`iss`、`aud`、`sub`、`exp`、`nbf`、`iat`、`jti`）。
- `token_type` 是保留字段。

## 黑名单

黑名单依赖 `Psr\SimpleCache\CacheInterface`。`blacklist_enabled=true` 时解析 token 会检查黑名单。缓存 key 由 `blacklist_prefix` + token 字符串的 SHA-256 哈希组成，不存原始 token。

```php
$token = $jwt->parseAccessToken($accessToken);

$jwt->addBlackList($token);   // 拉黑，返回 bool
$jwt->hasBlackList($token);   // 是否已拉黑，返回 bool
$jwt->removeBlackList($token); // 移出，返回 bool
```

登出、刷新后废弃旧访问令牌、挤下线等场景可用黑名单让旧 token 立即失效。

## 从请求解析 Token

默认绑定 `AuthHeaderParser`，从 `Authorization` 头读取 Bearer token（`Bearer` 后必须有空白字符，`Bearertoken` 不接受）。可通过 `setHeaderName()` / `setHeaderPrefix()` 改头名与前缀：

```php
use Larmias\JWTAuth\Contracts\ParserInterface;

$tokenString = $container->get(ParserInterface::class)->parse();
```

```
Authorization: Bearer eyJ0eXAiOiJKV1QiLCJhbGciOi...
```

改用 `RequestParser` 时，除 `Authorization` 头外还支持 `token` 头；查询参数 `?token=` 默认不读，需给请求设置属性 `jwt_allow_query_token=true`：

```php
$request = $request->withAttribute('jwt_allow_query_token', true);
```

不建议在普通接口用查询参数传 token（易进入日志、历史与 Referer）。

## 刷新 Token

```php
$refreshToken = $jwt->parseRefreshToken($refreshTokenString);
$userId = $refreshToken->claims()->get('sub');

// 可选：拉黑旧访问令牌
$oldAccessToken = $jwt->parseAccessToken($oldAccessTokenString);
$jwt->addBlackList($oldAccessToken);

$newAccessToken = $jwt->buildAccessToken($userId, ['name' => $user->name]);
```

若要让刷新令牌一次性使用，可在解析成功后把它加入黑名单，再签发新令牌。

## 多场景配置

场景配置会覆盖同名根配置：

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

两种使用方式：

```php
$adminJwt = $jwt->setScene('admin');           // 返回指定场景的新实例，不修改原实例

use Larmias\JWTAuth\Contracts\JWTFactoryInterface;
$adminJwt = $container->get(JWTFactoryInterface::class)->get('admin'); // 按场景取独立实例
```

未配置的场景抛 `JWTException: JWT scene [xxx] is not configured`。

## 算法选择

HMAC（对称）用同一个 `secret` 签名与验签，生产环境需足够长且随机：

```php
'alg' => 'HS256',
'secret' => env('JWT_SECRET'),
```

RSA / ECDSA（非对称）用私钥签名、公钥验签，支持 `RS256` / `RS384` / `RS512` / `ES256` / `ES384` / `ES512`：

```php
'alg' => 'RS256',
'keys' => [
    'private' => 'file:///path/to/private.key',
    'public' => 'file:///path/to/public.key',
],
```

## 异常

| 异常 | 场景 |
| --- | --- |
| `TokenExpiredException` | token 已过期。 |
| `TokenBlacklistException` | token 已加入黑名单。 |
| `TokenValidException` | 结构错误、签名不匹配、类型不符或其他校验失败。 |
| `JWTException` | 场景未配置等，继承 `RuntimeException`（密钥缺失、算法不支持也抛 `RuntimeException`）。 |

## 登录与登出示例

```php
// 登录：签发双令牌
return [
    'access_token' => $jwt->buildAccessToken((string)$user->id, [
        'name' => $user->name,
        'email' => $user->email,
    ])->toString(),
    'refresh_token' => $jwt->buildRefreshToken((string)$user->id)->toString(),
    'token_type' => 'Bearer',
    'expires_in' => $jwt->getConfig('ttl', 3600),
];

// 登出：拉黑当前访问令牌
$token = $jwt->parseAccessToken($accessToken);
$jwt->addBlackList($token);
```

中间件中校验：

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
            $token = $this->jwt->parseAccessToken($this->parser->parse());
            return $handler->handle($request->withAttribute('jwt_token', $token));
        } catch (JWTException) {
            // 返回 401 响应
        }
    }
}
```
