<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Contracts;

use Closure;
use Lcobucci\JWT\UnencryptedToken;

interface JWTInterface
{
    /**
     * 构建授权访问TOKEN
     * @param string $identifier
     * @param array|Closure $claims
     * @return UnencryptedToken
     */
    public function buildAccessToken(string $identifier, array|Closure $claims = []): UnencryptedToken;

    /**
     * 构建刷新授权访问token
     * @param string $identifier
     * @param array|Closure $claims
     * @return UnencryptedToken
     */
    public function buildRefreshToken(string $identifier, array|Closure $claims = []): UnencryptedToken;

    /**
     * 解析授权访问token
     * @param string $token
     * @return UnencryptedToken
     */
    public function parseAccessToken(string $token): UnencryptedToken;

    /**
     * 解析刷新授权访问token
     * @param string $token
     * @return UnencryptedToken
     */
    public function parseRefreshToken(string $token): UnencryptedToken;

    /**
     * 拉黑token
     * @param UnencryptedToken $token
     * @return bool
     */
    public function addBlackList(UnencryptedToken $token): bool;

    /**
     * 该token是否被拉黑
     * @param UnencryptedToken $token
     * @return bool
     */
    public function hasBlackList(UnencryptedToken $token): bool;

    /**
     * 移除token黑名单
     * @param UnencryptedToken $token
     * @return bool
     */
    public function removeBlackList(UnencryptedToken $token): bool;

    /**
     * 获取当前场景
     * @return string
     */
    public function getScene(): string;

    /**
     * 设置当前场景
     * @param string $scene
     * @return JWTInterface
     */
    public function setScene(string $scene = 'default'): JWTInterface;

    /**
     * 获取场景配置
     * @param string $scene
     * @return array
     */
    public function getSceneConfig(string $scene = 'default'): array;

    /**
     * 设置场景配置
     * @param string $scene
     * @param array $value
     * @return JWTInterface
     */
    public function setSceneConfig(string $scene = 'default', array $value = []): JWTInterface;

    /**
     * 获取当前场景配置
     * @param string|null $key
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed;
}