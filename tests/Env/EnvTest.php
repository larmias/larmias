<?php

declare(strict_types=1);

namespace LarmiasTest\Env;

use InvalidArgumentException;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\DotEnvInterface;
use Larmias\Env\DotEnv;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class EnvTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach (['LARMIAS_ENV_TEST_EXPORT', 'LARMIAS_ENV_TEST_PLAIN', 'LARMIAS_ENV_TEST_MAGIC', 'LARMIAS_ENV_TEST_A', 'LARMIAS_ENV_TEST_B', 'LARMIAS_ENV_TEST_UNSET', 'LARMIAS_ENV_TEST_BASE', 'LARMIAS_ENV_TEST_NESTED', 'LARMIAS_ENV_TEST_SPACES'] as $name) {
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }

        parent::tearDown();
    }

    /**
     * @throws Throwable
     */
    public function testGet(): void
    {
        $dotEnv = $this->getDotEnv();
        $this->assertSame($dotEnv->get('APP_NAME'), 'LARMIAS');
        $this->assertSame($dotEnv->get('APP_DEBUG'), true);
        $this->assertSame($dotEnv->get('APP_URL'), 'http://localhost');
        $this->assertSame($dotEnv->get('DB_PASSWORD'), '#/\a123d=!da&^*');
        $this->assertSame($dotEnv->get('REDIS_PASSWORD'), null);
        $this->assertSame($dotEnv->get('AWS_USE_PATH_STYLE_ENDPOINT'), false);
        $this->assertSame($dotEnv->get('DB_PORT'), '3306');
    }

    /**
     * @throws Throwable
     */
    public function getDotEnv(): DotEnvInterface
    {
        /** @var DotEnvInterface $dotEnv */
        $dotEnv = ApplicationContext::getContainer()->make(DotEnv::class, [], true);
        $dotEnv->load(__DIR__ . '/.env.example');
        return $dotEnv;
    }

    public function testLoadMissingFileReturnsFalse(): void
    {
        $this->assertFalse((new DotEnv())->load(__DIR__ . '/.env.does-not-exist'));
    }

    public function testExportPrefixAndComments(): void
    {
        $path = $this->writeEnvFile("export LARMIAS_ENV_TEST_EXPORT=value\n# comment\nLARMIAS_ENV_TEST_PLAIN=plain\n");

        try {
            $dotEnv = new DotEnv();
            $this->assertTrue($dotEnv->load($path));
            $this->assertSame('value', $dotEnv->get('LARMIAS_ENV_TEST_EXPORT'));
            $this->assertSame('plain', $dotEnv->get('LARMIAS_ENV_TEST_PLAIN'));
            $this->assertFalse($dotEnv->has('export LARMIAS_ENV_TEST_EXPORT'));
        } finally {
            unlink($path);
        }
    }

    public function testSetNullAndMagicAccess(): void
    {
        $dotEnv = new DotEnv();

        $dotEnv->set('LARMIAS_ENV_TEST_MAGIC', 'value');
        $this->assertSame('value', $dotEnv->LARMIAS_ENV_TEST_MAGIC);
        $this->assertTrue(isset($dotEnv->LARMIAS_ENV_TEST_MAGIC));

        $dotEnv->LARMIAS_ENV_TEST_MAGIC = 'changed';
        $this->assertSame('changed', $dotEnv['LARMIAS_ENV_TEST_MAGIC']);

        $dotEnv->set('LARMIAS_ENV_TEST_MAGIC', null);
        $this->assertSame('', $dotEnv->get('LARMIAS_ENV_TEST_MAGIC'));

        $dotEnv->set(['LARMIAS_ENV_TEST_A' => 1, 'LARMIAS_ENV_TEST_B' => 2]);
        $this->assertSame('1', $dotEnv->get('LARMIAS_ENV_TEST_A'));
        $this->assertSame('2', $dotEnv->get('LARMIAS_ENV_TEST_B'));
    }

    public function testArrayAccessUnsetRemovesVariable(): void
    {
        $dotEnv = new DotEnv();
        $dotEnv['LARMIAS_ENV_TEST_UNSET'] = 'value';

        $this->assertTrue($dotEnv->has('LARMIAS_ENV_TEST_UNSET'));

        unset($dotEnv['LARMIAS_ENV_TEST_UNSET']);

        $this->assertFalse($dotEnv->has('LARMIAS_ENV_TEST_UNSET'));
        $this->assertNull($dotEnv->get('LARMIAS_ENV_TEST_UNSET', null));
    }

    public function testNestedVariables(): void
    {
        $dotEnv = new DotEnv();
        $dotEnv->set('LARMIAS_ENV_TEST_BASE', 'base');

        $path = $this->writeEnvFile('LARMIAS_ENV_TEST_NESTED=${LARMIAS_ENV_TEST_BASE}/suffix' . "\n");
        try {
            $dotEnv->load($path);
            $this->assertSame('base/suffix', $dotEnv->get('LARMIAS_ENV_TEST_NESTED'));
        } finally {
            unlink($path);
        }
    }

    public function testUnquotedSpacesAreRejected(): void
    {
        $path = $this->writeEnvFile('LARMIAS_ENV_TEST_SPACES=has spaces' . "\n");

        try {
            $this->expectException(InvalidArgumentException::class);
            (new DotEnv())->load($path);
        } finally {
            unlink($path);
        }
    }

    private function writeEnvFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'larmias-env-test-');
        file_put_contents($path, $content);
        return $path;
    }
}
