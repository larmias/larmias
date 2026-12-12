<?php

declare(strict_types=1);

namespace LarmiasTest\Di;

use Larmias\Contracts\Annotation\AnnotationInterface;
use Larmias\Contracts\Di\ClassScannerInterface;
use Larmias\Di\AnnotationCollector;
use Larmias\Di\Container;
use LarmiasTest\Di\Annotation\Classes;
use LarmiasTest\Di\Annotation\Method;
use LarmiasTest\Di\Annotation\ParentClasses;
use LarmiasTest\Di\Annotation\Props;
use LarmiasTest\Di\Classes\BaseUser;
use LarmiasTest\Di\Classes\User;
use PHPUnit\Framework\Attributes\Group;

use function Larmias\Framework\app;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class AnnotationTest extends TestCase
{
    public function testAnnotationParse(): void
    {
        /** @var AnnotationInterface $annotation */
        $annotation = Container::getInstance()->make(AnnotationInterface::class);
        $annotation->parse(BaseUser::class);
        $annotation->parse(User::class);

        $classAnnotation = AnnotationCollector::get(sprintf('%s.class', User::class));
        $this->assertSame(array_keys($classAnnotation), [
            ParentClasses::class,
            Classes::class,
        ]);

        $propAnnotation = AnnotationCollector::get(sprintf('%s.property', User::class));
        $this->assertSame(array_keys($propAnnotation), [
            'id', 'name', 'baseName', 'userInfo',
        ]);
        $this->assertSame(key($propAnnotation['id']), Props::class);

        $methodAnnotation = AnnotationCollector::get(sprintf('%s.method', User::class));
        $this->assertSame(key($methodAnnotation['getId']), Method::class);
    }

    public function testInject(): void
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

        /* @var User $user */
        Container::getInstance()->make(User::class, [], true);
        $this->assertTrue(true);
    }
}
