<?php

declare(strict_types=1);

namespace Larmias\Throttle;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\ThrottleInterface;
use Larmias\Throttle\Contracts\ThrottleDriverInterface;
use Larmias\Throttle\Driver\CounterSlider;
use function array_merge;
use function microtime;

class Throttle implements ThrottleInterface
{
    /**
     * @var array
     */
    protected array $config = [
        // 限流算法驱动
        'driver' => CounterSlider::class,
        // 键前缀
        'prefix' => 'throttle:',
    ];

    /**
     * @var ThrottleDriverInterface
     */
    protected ThrottleDriverInterface $driver;

    /**
     * @param ContainerInterface $container
     * @param ContextInterface $context
     * @param ConfigInterface $config
     */
    public function __construct(protected ContainerInterface $container, protected ContextInterface $context, ConfigInterface $config)
    {
        $this->config = array_merge($this->config, $config->get('throttle', []));
        /** @var ThrottleDriverInterface $driver */
        $driver = $this->container->make($this->config['driver']);
        $this->driver = $driver;
    }

    /**
     * @param string $key
     * @param array $rateLimit
     * @return bool
     */
    public function allow(string $key, array $rateLimit = []): bool
    {
        if ($key === '' || $rateLimit === []) {
            $this->context->destroy(__CLASS__ . '.allow');
            return true;
        }
        foreach ([0 => 'maxRequests', 1 => 'duration'] as $index => $field) {
            $value = $rateLimit[$index] ?? null;
            if (!is_int($value) || $value <= 0) {
                $this->context->destroy(__CLASS__ . '.allow');
                throw new InvalidArgumentException(sprintf('Throttle rule [%s]: %s must be a positive integer.', $key, $field));
            }
        }
        $key = $this->getKey($key);
        $microTime = microtime(true);
        [$maxRequests, $duration] = $rateLimit;
        $allow = $this->driver->allow($key, $microTime, $maxRequests, $duration);
        $this->context->set(__CLASS__ . '.allow', [
            'now_time' => (int)$microTime,
            'expire' => $duration,
            'max_requests' => $maxRequests,
            'remaining' => $maxRequests - $this->driver->getCurRequests(),
            'wait_seconds' => $this->driver->getWaitSeconds(),
        ]);
        return $allow;
    }

    /**
     * @return array
     */
    public function getAllowInfo(): array
    {
        return $this->context->get(__CLASS__ . '.allow', []);
    }

    /**
     * @param string $key
     * @return string
     */
    protected function getKey(string $key): string
    {
        return $this->config['prefix'] . $key;
    }
}
