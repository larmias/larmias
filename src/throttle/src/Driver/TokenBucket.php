<?php

declare(strict_types=1);

namespace Larmias\Throttle\Driver;

use Psr\SimpleCache\InvalidArgumentException;
use function floor;
use function min;
use function ceil;

class TokenBucket extends Driver
{
    /**
     * @param string $key
     * @param float $microTime
     * @param int $maxRequests
     * @param int $duration
     * @return bool
     * @throws InvalidArgumentException
     */
    public function allow(string $key, float $microTime, int $maxRequests, int $duration): bool
    {
        if ($maxRequests <= 0 || $duration <= 0) return false;

        $assistKey = $key . ':store_num';
        $rate = (float)$maxRequests / $duration;

        $lastTime = $this->cache->get($key, null);
        $storeNum = $this->cache->get($assistKey, null);

        $tokenLeft = $maxRequests;
        if ($lastTime !== null && $storeNum !== null) {
            $createNum = floor(($microTime - $lastTime) * $rate);
            $tokenLeft = (int)min($maxRequests, $storeNum + $createNum);
        }

        if ($tokenLeft < 1) {
            $this->setCurRequests($maxRequests);
            $this->setWaitSeconds((int)ceil((1 - $storeNum) / $rate - ($microTime - $lastTime)));
            return false;
        }
        --$tokenLeft;
        $this->setCurRequests($maxRequests - $tokenLeft);
        $this->setWaitSeconds(0);
        $this->cache->set($key, $microTime, $duration);
        $this->cache->set($assistKey, $tokenLeft, $duration);
        return true;
    }
}
