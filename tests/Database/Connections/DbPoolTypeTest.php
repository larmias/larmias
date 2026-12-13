<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Connections;

use Larmias\Database\Connections\MysqlConnection;
use Larmias\Database\Connections\PgsqlConnection;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Pool\DbPool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class DbPoolTypeTest extends TestCase
{
    public function testPgsqlAliasesResolveToPgsqlConnection(): void
    {
        $pool = new class extends DbPool {
            public function __construct()
            {
            }

            public function classOf(string $type): string
            {
                return $this->connectionClass($type);
            }
        };

        // 与 DbManager 的查询构造器别名保持一致
        $this->assertSame(PgsqlConnection::class, $pool->classOf('pgsql'));
        $this->assertSame(PgsqlConnection::class, $pool->classOf('postgres'));
        $this->assertSame(PgsqlConnection::class, $pool->classOf('postgresql'));
        $this->assertSame(MysqlConnection::class, $pool->classOf('mysql'));
        $this->assertSame(SqliteConnection::class, $pool->classOf('sqlite'));
        $this->assertSame('', $pool->classOf('unknown'));
    }

    public function testSupportsSequenceOnlyForPgsqlDriver(): void
    {
        $pool = new class extends DbPool {
            public function __construct()
            {
            }

            public function supports(string $type): bool
            {
                $this->config = ['type' => $type];

                return $this->supportsSequence();
            }
        };

        $this->assertTrue($pool->supports('pgsql'));
        $this->assertTrue($pool->supports('postgres'));
        $this->assertTrue($pool->supports('postgresql'));
        // 自定义连接类无法按别名判断，交给连接自身的 SequenceInterface 实现
        $this->assertTrue($pool->supports(PgsqlConnection::class));

        $this->assertFalse($pool->supports('mysql'));
        $this->assertFalse($pool->supports('sqlite'));
        $this->assertFalse($pool->supports('unknown'));
        $this->assertFalse($pool->supports(MysqlConnection::class));
    }
}
