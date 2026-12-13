<?php

declare(strict_types=1);

namespace Larmias\Database\Connections;

use Larmias\Database\Contracts\SequenceInterface;
use PDOStatement;
use RuntimeException;
use Throwable;

use function array_map;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function rtrim;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strtoupper;

class PgsqlConnection extends PDOConnection implements SequenceInterface
{
    /**
     * 连接配置.
     * @var array<string, mixed>
     */
    protected array $config = [
        'host' => '127.0.0.1',
        'port' => 5432,
        'username' => '',
        'password' => '',
        'database' => '',
        'schema' => 'public',
        'charset' => 'utf8',
        'dsn' => '',
        'socket' => '',
        'options' => [],
        'pg_options' => [],
        'prefix' => '',
        'retry_times' => 1,
        'savepoints' => true,
    ];

    /**
     * 解析连接信息.
     * @param array<string, mixed> $config
     */
    public function parseDsn(array $config): string
    {
        if (! empty($config['dsn'])) {
            return $config['dsn'];
        }

        $host = ! empty($config['socket']) ? $config['socket'] : $config['host'];
        $params = [
            'host' => $host,
            'port' => $config['port'] ?? null,
            'dbname' => $config['database'] ?? null,
        ];

        // 常用的 libpq 连接参数可以直接配置，其余参数通过 pg_options 传入
        foreach (['sslmode', 'application_name', 'connect_timeout', 'service'] as $key) {
            if (! empty($config[$key])) {
                $params[$key] = $config[$key];
            }
        }

        $pgOptions = $config['pg_options'] ?? [];
        foreach (is_array($pgOptions) ? $pgOptions : [] as $key => $value) {
            $params[$key] = $value;
        }

        $dsn = 'pgsql:';
        foreach ($params as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            // libpq 的值必须用单引号包裹并转义，否则空格、引号等字符会破坏连接串
            $dsn .= $key . "='" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value) . "';";
        }

        return rtrim($dsn, ';');
    }

    /**
     * 连接数据库.
     */
    public function connect(): bool
    {
        if (! parent::connect()) {
            return false;
        }

        $charset = (string) ($this->config['charset'] ?? '');
        if ($charset !== '') {
            $this->pdo->exec('SET NAMES ' . $this->pdo->quote($this->normalizeCharset($charset)));
        }

        // 让不带 schema 前缀的查询落在配置的 schema 上
        $schema = (string) ($this->getConfig('schema') ?? '');
        if ($schema !== '') {
            $this->pdo->exec('SET search_path TO ' . $this->quoteIdentifier($schema));
        }

        return true;
    }

    /**
     * 转义标识符.
     */
    public function quoteIdentifier(string $name): string
    {
        return implode('.', array_map(
            static fn (string $segment): string => '"' . str_replace('"', '""', $segment) . '"',
            explode('.', $name)
        ));
    }

    /**
     * 获取表列信息.
     * @return array<string, array<string, mixed>>
     * @throws Throwable
     */
    public function getTableColumnInfo(string $table): array
    {
        [$schema, $tableName] = $this->resolveSchemaTable($table);

        $sql = 'SELECT c.column_name AS "field",'
            . ' c.data_type AS "type",'
            . ' c.is_nullable AS "nullable",'
            . ' c.column_default AS "default",'
            . ' c.is_identity AS "identity",'
            . ' EXISTS ('
            . '   SELECT 1 FROM information_schema.table_constraints tc'
            . '   INNER JOIN information_schema.key_column_usage kcu'
            . '     ON tc.constraint_name = kcu.constraint_name'
            . '    AND tc.constraint_schema = kcu.constraint_schema'
            . "   WHERE tc.constraint_type = 'PRIMARY KEY'"
            . '     AND tc.table_schema = c.table_schema'
            . '     AND tc.table_name = c.table_name'
            . '     AND kcu.column_name = c.column_name'
            . ' ) AS "primary_key"'
            . ' FROM information_schema.columns c'
            . ' WHERE c.table_schema = ? AND c.table_name = ?'
            . ' ORDER BY c.ordinal_position';

        $result = $this->query($sql, [$schema, $tableName])->getResultSet();

        $info = [];
        foreach ($result as $item) {
            $default = $item['default'];
            $info[$item['field']] = [
                'name' => $item['field'],
                'type' => $item['type'],
                'notnull' => $item['nullable'] === 'NO',
                'default' => $default,
                'primary_key' => $this->normalizeBool($item['primary_key']),
                'auto_incr' => $this->normalizeBool($item['identity'])
                    || (is_string($default) && str_starts_with($default, 'nextval(')),
                'comment' => '',
            ];
        }

        return $info;
    }

    public function getLastInsertId(?string $name = null): ?string
    {
        try {
            $insertId = $this->pdo->lastInsertId($name);
        } catch (Throwable) {
            // 未使用序列时 lastval 未定义，忽略即可
            return null;
        }

        return $insertId === false || $insertId === '' ? null : $insertId;
    }

    /**
     * 显式写入自增主键后同步序列：推进到不小于当前最大主键的位置，并且不回退（其它会话可能已预取了更大的值）.
     * @param string $table
     * @param string $column
     */
    public function syncSequence(string $table, string $column): void
    {
        // 主键列不是序列列，或当前账号没有 setval 权限时不需要同步
        $sequence = $this->query(
            'SELECT s.sequence FROM (SELECT pg_get_serial_sequence(?, ?) AS sequence) s'
            . " WHERE has_sequence_privilege(s.sequence, 'UPDATE')",
            [$table, $column]
        )->getResultSet()[0]['sequence'] ?? null;

        if ($sequence === null) {
            return;
        }

        // 序列名由数据库生成并已正确加引号，可以直接作为标识符使用
        $this->query(
            'SELECT setval(?::regclass, GREATEST('
            . 'COALESCE((SELECT MAX(' . $this->quoteIdentifier($column) . ') FROM ' . $this->quoteIdentifier($table) . '), 0),'
            . ' (SELECT CASE WHEN is_called THEN last_value ELSE 0 END FROM ' . $sequence . '),'
            . ' 1))',
            [$sequence]
        );
    }

    /**
     * options 是 PDO 属性数组，libpq 连接参数请使用 pg_options.
     * @return array
     */
    protected function getOptions(): array
    {
        if (! is_array($this->config['options'] ?? [])) {
            throw new RuntimeException('The pgsql "options" config must be an array of PDO attributes, use "pg_options" for libpq connection parameters');
        }

        return parent::getOptions();
    }

    /**
     * 兼容 MySQL 的字符集写法（PostgreSQL 没有 utf8mb4）.
     */
    protected function normalizeCharset(string $charset): string
    {
        return match (strtoupper($charset)) {
            'UTF8', 'UTF8MB4', 'UTF-8' => 'UTF8',
            default => $charset,
        };
    }

    /**
     * 获取缓存key：同名表在不同 schema 下是不同的表.
     * @param string $table
     * @return string
     */
    protected function getSchemaCacheKey(string $table): string
    {
        return parent::getSchemaCacheKey(((string) $this->getConfig('schema')) . '.' . $table);
    }

    /**
     * 获取插入语句的返回值：只有 RETURNING 能可靠取回主键，LASTVAL 返回的是会话中最近用过的任意序列.
     */
    protected function extractInsertId(PDOStatement $statement, string $sql): ?string
    {
        if (! $this->isInsertSql($sql) || $statement->columnCount() === 0) {
            return null;
        }

        $value = $statement->fetchColumn();
        $statement->closeCursor();

        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * 解析表所在的 schema 与表名：带前缀的直接取用，不带前缀的按 search_path 解析，解析不到时退回配置的 schema.
     * @return array{0: string, 1: string}
     */
    protected function resolveSchemaTable(string $table): array
    {
        if (str_contains($table, '.')) {
            return $this->parseSchemaTable($table);
        }

        $resolved = $this->query(
            'SELECT n.nspname AS "schema", c.relname AS "table" FROM pg_class c'
            . ' INNER JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass(?)',
            [$table]
        )->getResultSet()[0] ?? null;

        if ($resolved !== null) {
            return [(string) $resolved['schema'], (string) $resolved['table']];
        }

        return [(string) ($this->getConfig('schema') ?: 'public'), $table];
    }

    /**
     * 解析 schema 与表名.
     * @return array{0: string, 1: string}
     */
    protected function parseSchemaTable(string $table): array
    {
        if (str_contains($table, '.')) {
            return array_map(
                static fn (string $segment): string => trim($segment, '"'),
                explode('.', $table, 2)
            );
        }

        return [(string) ($this->getConfig('schema') ?: 'public'), $table];
    }

    /**
     * 归一化布尔值
     */
    protected function normalizeBool(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 't', 'true', 'YES'], true);
    }
}
