<?php

declare(strict_types=1);

namespace LarmiasTest\Cache;

use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\CacheInterface;
use PHPUnit\Framework\TestCase as BaseTestCase;

class TestCase extends BaseTestCase
{
    /**
     * @return void
     * @throws \Throwable
     */
    public function setUp(): void
    {
    }

    public function getFileDriver(): CacheInterface
    {
        return $this->getCacheManager()->get('file');
    }

    public function getRedisDriver(): CacheInterface
    {
        return $this->getCacheManager()->get('redis');
    }

    public function getCacheManager(): CacheManagerInterface
    {
        return ApplicationContext::getContainer()->get(CacheManagerInterface::class);
    }
}