<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Connections;

use Larmias\Database\Connections\MysqlConnection;
use Larmias\Database\Connections\PgsqlConnection;
use Larmias\Database\Connections\SqliteConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SavepointSupportTest extends TestCase
{
    public function testPdoDriversSupportSavepoints(): void
    {
        $this->assertTrue((new MysqlConnection())->supportsSavepoints());
        $this->assertTrue((new SqliteConnection())->supportsSavepoints());
        $this->assertTrue((new PgsqlConnection())->supportsSavepoints());
    }

    public function testSavepointsCanBeDisabledByConfig(): void
    {
        $this->assertFalse((new MysqlConnection(['savepoints' => false]))->supportsSavepoints());
        $this->assertFalse((new SqliteConnection(['savepoints' => false]))->supportsSavepoints());
        $this->assertFalse((new PgsqlConnection(['savepoints' => false]))->supportsSavepoints());
    }

    public function testPgsqlDsnQuotesAndEscapesValues(): void
    {
        $connection = new PgsqlConnection([
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'application_name' => "My App's \\ worker",
        ]);

        // 值里的空格、引号、反斜杠不能破坏连接串
        $this->assertSame(
            "pgsql:host='127.0.0.1';port='5432';dbname='app';application_name='My App\\'s \\\\ worker'",
            $connection->parseDsn($connection->getConfig())
        );
    }

    public function testPgsqlDsnKeepsCommonLibpqParameters(): void
    {
        $connection = new PgsqlConnection([
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'sslmode' => 'require',
            'connect_timeout' => 3,
        ]);

        $this->assertSame(
            "pgsql:host='127.0.0.1';port='5432';dbname='app';sslmode='require';connect_timeout='3'",
            $connection->parseDsn($connection->getConfig())
        );
    }

    public function testPgsqlDsnReadsLibpqOptionsFromPgOptions(): void
    {
        $connection = new PgsqlConnection([
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'pg_options' => ['options' => '-c search_path=reporting', 'sslcert' => '/certs/client.crt'],
        ]);

        $this->assertSame(
            "pgsql:host='127.0.0.1';port='5432';dbname='app';options='-c search_path=reporting';sslcert='/certs/client.crt'",
            $connection->parseDsn($connection->getConfig())
        );
    }

    public function testPgsqlDsnIgnoresEmptyValuesAndKeepsPdoOptionsOutOfDsn(): void
    {
        $connection = new PgsqlConnection([
            'host' => '127.0.0.1',
            'port' => 5432,
            'database' => 'app',
            'sslmode' => '',
            'options' => [\PDO::ATTR_TIMEOUT => 3],
        ]);

        // options 是 PDO 属性数组，不能出现在连接串里
        $this->assertSame(
            "pgsql:host='127.0.0.1';port='5432';dbname='app'",
            $connection->parseDsn($connection->getConfig())
        );
    }

    public function testPgsqlDsnUsesConfiguredDsnAsIs(): void
    {
        $connection = new PgsqlConnection(['dsn' => 'pgsql:host=db.internal;dbname=app']);

        $this->assertSame('pgsql:host=db.internal;dbname=app', $connection->parseDsn($connection->getConfig()));
    }
}
