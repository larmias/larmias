<?php

declare(strict_types=1);

use function Larmias\Support\env;

return [
    // 登录方式，sso为单点登录，mpop为多点登录
    'login_type' => env('JWT_LOGIN_TYPE', 'mpop'),

    // 对称算法密钥，生产环境必须配置随机强密钥
    'secret' => env('JWT_SECRET'),

    // JWT_SECRET 是否为 base64 编码后的密钥
    'secret_base64_encoded' => env('JWT_SECRET_BASE64_ENCODED', false),

    /**
     * JWT 权限keys
     * 对称算法: HS256, HS384 & HS512 使用 `JWT_SECRET`.
     * 非对称算法: RS256, RS384 & RS512 / ES256, ES384 & ES512 使用下面的公钥私钥.
     */
    'keys' => [
        // 公钥，例如：'file:///path/to/public/key'
        'public' => env('JWT_PUBLIC_KEY'),
        // 私钥，例如：'file:///path/to/private/key'
        'private' => env('JWT_PRIVATE_KEY'),
    ],

    // token过期时间，单位为秒
    'ttl' => env('JWT_TTL', 3600),

    // 刷新token过期时间
    'refresh_ttl' => env('JWT_REFRESH_TTL', 7200),

    // 校验 iat/nbf/exp 时允许的时钟偏移，单位为秒
    'leeway' => env('JWT_LEEWAY', 0),

    // jwt的header加密算法
    'alg' => env('JWT_ALG', 'HS256'),

    /**
     * 支持的算法
     */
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

    // 对称算法名称
    'symmetry_algs' => [
        'HS256',
        'HS384',
        'HS512'
    ],
    // 非对称算法名称
    'asymmetric_algs' => [
        'RS256',
        'RS384',
        'RS512',
        'ES256',
        'ES384',
        'ES512',
    ],

    // 是否开启黑名单，单点登录和多点登录的注销、刷新使原token失效
    'blacklist_enabled' => env('JWT_BLACKLIST_ENABLED', true),

    // 黑名单缓存token时间，注意：该时间一定要设置比token过期时间要大一点，默认为1天,最好设置跟过期时间一样
    'blacklist_ttl' => env('JWT_BLACKLIST_CACHE_TTL', 86400),

    // 黑名单缓存的前缀
    'blacklist_prefix' => 'larmias_jwt',

    /**
     * 区分不同场景的token，下面的配置会自动覆盖根配置，比如application1会里面的数据会覆盖掉根数据
     * 下面的scene会和根数据合并
     */
    'scene' => [
        'default' => [],
    ]
];
