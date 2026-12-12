<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Composer\Autoload\ClassLoader;
use Larmias\Support\Composer;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ComposerTest extends TestCase
{
    public function testGetClassLoader(): void
    {
        $loader = Composer::getClassLoader();

        $this->assertInstanceOf(ClassLoader::class, $loader);
        $this->assertSame($loader, Composer::getClassLoader());
        $this->assertNotFalse($loader->findFile('Larmias\Support\Composer'));
    }
}
