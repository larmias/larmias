<?php

declare(strict_types=1);

namespace Larmias\JWTAuth;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\JWTAuth\Exceptions\JWTException;
use Larmias\JWTAuth\Contracts\JWTInterface;
use Throwable;
use function Larmias\Collection\data_get;

abstract class AbstractJWT implements JWTInterface
{
    /**
     * @var array
     */
    protected array $config = [];

    /**
     * @var string
     */
    protected string $scene = 'default';

    /**
     * @param ContainerInterface $container
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container)
    {
        $config = $this->container->get(ConfigInterface::class);
        $this->config = $config->get('jwt', []);
        $scenes = $this->config['scene'] ?? ['default' => []];
        unset($this->config['scene']);
        foreach ($scenes as $key => $scene) {
            $sceneConfig = array_merge($this->config, $scene);
            $this->setSceneConfig($key, $sceneConfig);
        }

        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    /**
     * 获取当前场景
     * @return string
     */
    public function getScene(): string
    {
        return $this->scene;
    }

    /**
     * 设置当前场景（返回场景隔离的实例，不修改当前共享实例）
     * @param string $scene
     * @return self
     */
    public function setScene(string $scene = 'default'): self
    {
        $instance = clone $this;
        $instance->scene = $scene;
        return $instance;
    }

    /**
     * 获取场景配置
     * @param string $scene
     * @return array
     */
    public function getSceneConfig(string $scene = 'default'): array
    {
        if (!isset($this->config[$scene])) {
            throw new JWTException(sprintf('JWT scene [%s] is not configured', $scene));
        }

        return $this->config[$scene];
    }

    /**
     * 设置场景配置
     * @param string $scene
     * @param array $value
     * @return self
     */
    public function setSceneConfig(string $scene = 'default', array $value = []): self
    {
        $this->config[$scene] = $value;
        return $this;
    }

    /**
     * 获取当前场景配置
     * @param string|null $key
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(?string $key = null, mixed $default = null): mixed
    {
        $config = $this->getSceneConfig($this->getScene());
        return data_get($config, $key, $default);
    }
}
