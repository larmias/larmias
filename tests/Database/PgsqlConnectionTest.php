<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Connections\PgsqlConnection;
use Larmias\Database\Connections\Schema;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

use function array_column;
use function extension_loaded;
use function getenv;
use function is_string;
use function trim;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class PgsqlConnectionTest extends TestCase
{
    /**
     * 连接测试专用表.
     */
    protected const TABLE = 't_pgsql_test';

    protected PgsqlConnection $connection;

    protected function setUp(): void
    {
        $database = getenv('DB_PGSQL_DATABASE');

        if (! extension_loaded('pdo_pgsql') || $database === false || $database === '') {
            $this->markTestSkipped('pdo_pgsql 未加载或未配置 DB_PGSQL_DATABASE');
        }

        Schema::flush();

        $this->connection = $this->newConnection();

        $this->connection->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $this->connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id serial PRIMARY KEY,
            name varchar(50) NOT NULL DEFAULT \'\',
            score numeric(10,2) NOT NULL DEFAULT 0,
            flag boolean NOT NULL DEFAULT false,
            created_at timestamp without time zone DEFAULT NULL
        )');
    }

    protected function tearDown(): void
    {
        try {
            $this->connection->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    /**
     * 基于测试环境变量创建连接，可覆盖部分配置.
     * @param array<string, mixed> $override
     */
    protected function newConnection(array $override = []): PgsqlConnection
    {
        return new PgsqlConnection($override + [
            'host' => getenv('DB_PGSQL_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('DB_PGSQL_PORT') ?: 5432),
            'username' => getenv('DB_PGSQL_USERNAME') ?: 'postgres',
            'password' => getenv('DB_PGSQL_PASSWORD') ?: '',
            'database' => (string) getenv('DB_PGSQL_DATABASE'),
            'schema' => getenv('DB_PGSQL_SCHEMA') ?: 'public',
            'charset' => getenv('DB_PGSQL_CHARSET') ?: 'utf8',
        ]);
    }

    public function testInsertGetIdWithReturning(): void
    {
        $result = $this->connection->execute(
            'INSERT INTO ' . self::TABLE . ' (name, score, flag) VALUES (?, ?, ?) RETURNING id',
            ['first', 1.5, true]
        );

        $insertId = $result->getInsertId();

        $this->assertNotNull($insertId);
        $this->assertGreaterThan(0, (int) $insertId);
        $this->assertSame(1, $result->getRowCount());
    }

    public function testPlainInsertDoesNotThrow(): void
    {
        $result = $this->connection->execute(
            'INSERT INTO ' . self::TABLE . ' (name) VALUES (?)',
            ['plain']
        );

        $this->assertSame(1, $result->getRowCount());
        $this->assertTrue($this->connection->ping());
    }

    public function testQuery(): void
    {
        $this->connection->execute(
            'INSERT INTO ' . self::TABLE . ' (name, score, flag) VALUES (?, ?, ?) RETURNING id',
            ['john', 2.5, false]
        );

        $result = $this->connection->query('SELECT name, score, flag FROM ' . self::TABLE . ' WHERE name = ?', ['john']);
        $row = $result->getResultSet()[0];

        $this->assertSame('john', $row['name']);
        $this->assertSame('2.50', $row['score']);
    }

    public function testSchemaInfo(): void
    {
        $schema = $this->connection->getSchemaInfo(self::TABLE);

        $this->assertSame(['id', 'name', 'score', 'flag', 'created_at'], $schema['fields']);
        $this->assertSame(['id'], $schema['primaryKey']);
        $this->assertSame(['id'], $schema['autoIncr']);
        $this->assertSame(Schema::TYPE_INT, $schema['type']['id']);
        $this->assertSame(Schema::TYPE_STRING, $schema['type']['name']);
        $this->assertSame(Schema::TYPE_FLOAT, $schema['type']['score']);
        $this->assertSame(Schema::TYPE_BOOL, $schema['type']['flag']);
        $this->assertSame(Schema::TYPE_TIMESTAMP, $schema['type']['created_at']);
    }

    public function testTransactionRollback(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute(
            'INSERT INTO ' . self::TABLE . ' (name) VALUES (?)',
            ['rolled back']
        );
        $this->connection->rollback();

        $count = $this->connection->query('SELECT COUNT(*) AS total FROM ' . self::TABLE)->getResultSet()[0]['total'];

        $this->assertSame(0, (int) $count);
    }

    public function testNestedSavepointRollback(): void
    {
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?)', ['outer']);
        $this->connection->beginTransaction();
        $this->connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?)', ['inner']);
        $this->connection->rollback();
        $this->connection->commit();

        $rows = $this->connection->query('SELECT name FROM ' . self::TABLE . ' ORDER BY id')->getResultSet();

        $this->assertSame(['outer'], array_column($rows, 'name'));
    }

    public function testPlainInsertHasNoInsertId(): void
    {
        // 让会话里的序列先被用过一次，之后 LASTVAL 返回的就是这个旧值
        $this->connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?) RETURNING id', ['first']);

        $result = $this->connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?)', ['plain']);

        $this->assertSame(1, $result->getRowCount());
        $this->assertNull($result->getInsertId());
    }

    public function testExplicitIdInsertHasNoInsertId(): void
    {
        $result = $this->connection->execute('INSERT INTO ' . self::TABLE . ' (id, name) VALUES (?, ?)', [100, 'explicit']);

        $this->assertSame(1, $result->getRowCount());
        $this->assertNull($result->getInsertId());
    }

    public function testCharsetAcceptsMysqlNames(): void
    {
        $connection = $this->newConnection(['charset' => 'utf8mb4']);

        $this->assertSame('UTF8', $connection->query('SHOW client_encoding')->getResultSet()[0]['client_encoding']);
    }

    public function testSchemaConfigAppliesToQueriesAndSchemaInfo(): void
    {
        $schema = 'larmias_pgsql_schema_test';
        $table = self::TABLE . '_scoped';

        $this->connection->execute('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
        $this->connection->execute('CREATE SCHEMA ' . $schema);

        try {
            $scoped = $this->newConnection(['schema' => $schema]);
            $scoped->execute('CREATE TABLE ' . $table . ' (id serial PRIMARY KEY, title text NOT NULL)');

            // 不带前缀的查询落在配置的 schema 上
            $this->assertSame($schema, trim($scoped->query('SHOW search_path')->getResultSet()[0]['search_path'], '"'));
            $scoped->execute('INSERT INTO ' . $table . ' (title) VALUES (?)', ['scoped']);
            $this->assertSame(1, (int) $scoped->query('SELECT COUNT(*) AS total FROM ' . $table)->getResultSet()[0]['total']);
            $this->assertSame(['id', 'title'], $scoped->getSchemaInfo($table)['fields']);

            // 同名表在不同 schema 下是不同的表，列信息不能互相串用
            $this->connection->execute('CREATE TABLE ' . $table . ' (id serial PRIMARY KEY, name text NOT NULL, extra text)');
            $this->assertSame(['id', 'name', 'extra'], $this->connection->getSchemaInfo($table)['fields']);
            $this->assertSame(['id', 'title'], $scoped->getSchemaInfo($table)['fields']);
        } finally {
            $this->connection->execute('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
            $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function testConnectionParametersArePassedToServer(): void
    {
        $name = "larmias test's \\ app";
        $connection = $this->newConnection(['application_name' => $name]);

        $this->assertSame($name, $connection->query('SHOW application_name')->getResultSet()[0]['application_name']);
    }

    public function testPgOptionsArePassedToServer(): void
    {
        // schema 置空时不接管 search_path，连接参数里的设置才会生效
        $connection = $this->newConnection([
            'schema' => '',
            'pg_options' => ['options' => '-c search_path=pg_catalog'],
        ]);

        $this->assertSame('pg_catalog', $connection->query('SHOW search_path')->getResultSet()[0]['search_path']);
    }

    public function testSchemaConfigTakesPrecedenceOverConnectionParameters(): void
    {
        $connection = $this->newConnection(['pg_options' => ['options' => '-c search_path=pg_catalog']]);

        $this->assertSame(
            trim($connection->getConfig('schema'), '"'),
            trim($connection->query('SHOW search_path')->getResultSet()[0]['search_path'], '"')
        );
    }

    public function testOptionsAreAppliedAsPdoAttributes(): void
    {
        $connection = $this->newConnection(['options' => [PDO::ATTR_STRINGIFY_FETCHES => true]]);

        $this->assertSame('1', $connection->query('SELECT 1 AS number')->getResultSet()[0]['number']);
    }

    public function testStringOptionsAreRejectedWithHint(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('pg_options');

        $this->newConnection(['options' => '-c search_path=public'])->connect();
    }

    public function testIntervalColumnIsNotMappedToInt(): void
    {
        $table = self::TABLE . '_interval';
        $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        $this->connection->execute('CREATE TABLE ' . $table . ' (id serial PRIMARY KEY, duration interval NOT NULL)');

        try {
            $schema = $this->connection->getSchemaInfo($table);

            $this->assertSame(Schema::TYPE_INT, $schema['type']['id']);
            $this->assertSame(Schema::TYPE_STRING, $schema['type']['duration']);
        } finally {
            $this->connection->execute('DROP TABLE IF EXISTS ' . $table);
        }
    }

    public function testLastInsertIdIsStringOrNull(): void
    {
        $this->connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?)', ['id-check']);

        $this->assertTrue($this->connection->getLastInsertId() === null || is_string($this->connection->getLastInsertId()));
    }
}
