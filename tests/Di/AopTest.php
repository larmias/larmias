<?php

declare(strict_types=1);

namespace LarmiasTest\Di;

use Larmias\Contracts\Aop\AopInterface;
use Larmias\Contracts\Di\ClassScannerInterface;
use Larmias\Di\Container;
use Larmias\Support\Reflection\ReflectionManager;
use LarmiasTest\Di\Classes\User;
use LarmiasTest\Di\Classes\UserInfo;
use Throwable;
use function Larmias\Framework\app;

class AopTest extends TestCase
{
    /**
     * @return void
     */
    public function testGenerateProxyClass(): void
    {
        /** @var AopInterface $aop */
        $aop = Container::getInstance()->make(AopInterface::class);
        $file = app()->getRuntimePath() . '/User_Proxy.php';
        file_put_contents($file, $aop->generateProxyClass(User::class, __DIR__ . '/Classes/User.php'));
        $this->assertTrue(is_file($file));
    }

    /**
     * @return void
     */
    public function testClassScanGenerateProxyClass(): void
    {
        $config = [
            'include_path' => [
                __DIR__ . '/Classes',
            ],
            'runtime_path' => app()->getRuntimePath() . '/generation-test',
        ];
        /** @var ClassScannerInterface $classScanner */
        $classScanner = Container::getInstance()->make(ClassScannerInterface::class, ['config' => $config], true);
        $classScanner->generateProxyClassMap();
        $this->assertFileExists($classScanner->getProxyClassMap()[User::class]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function testClassScanProxyClass(): void
    {
        $config = [
            'include_path' => [
                __DIR__ . '/Classes',
            ],
            'runtime_path' => app()->getRuntimePath(),
        ];
        /** @var ClassScannerInterface $classScanner */
        $classScanner = Container::getInstance()->make(ClassScannerInterface::class, ['config' => $config], true);
        $map = $classScanner->getProxyClassMap();
        self::assertArrayHasKey(User::class, $map);
        $user = Container::getInstance()->get(User::class);
        self::assertSame(realpath($map[User::class]), ReflectionManager::reflectClass($user)->getFileName());
        $calls = Classes\UserAspect::$calls;
        self::assertSame(1, $user->getId());
        self::assertGreaterThan($calls, Classes\UserAspect::$calls);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function testInvokerClassMethod(): void
    {
        $config = [
            'include_path' => [
                __DIR__ . '/Classes',
            ],
            'runtime_path' => app()->getRuntimePath(),
        ];
        /** @var ClassScannerInterface $classScanner */
        $classScanner = Container::getInstance()->make(ClassScannerInterface::class, ['config' => $config], true);
        $classScanner->scan();
        /** @var UserInfo $userInfo */
        $userInfo = Container::getInstance()->get(UserInfo::class);
        $result = Container::getInstance()->invoke([$userInfo, 'getUserInfo']);
        $this->assertSame($result['id'], 2);
    }
}